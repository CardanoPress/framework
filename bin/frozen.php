<?php

/**
 * Checks that every 3.x release ships the 2.x files exactly as the base tag does.
 *
 * Usage: php bin/frozen.php [<base-tag>]   (default v2.19.6; the tag must be fetched)
 *
 * The shipped files are the ones a release archive holds: tracked, without `export-ignore`.
 * Compared with the base tag, the working tree must:
 *  - keep every shipped file byte for byte, except composer.json (below) and the files in
 *    EXCEPTED_FILES, each of which must match its listed blob exactly;
 *  - add shipped files only under src/Chain/;
 *  - keep composer.json the same in every key Composer reads when the package is a dependency,
 *    except require.php, which must be ^8.2;
 *  - keep the public API of the 2.x classes, compared through bin/surface.php.
 *
 * Prints PASS or FAIL per check and exits 1 on any FAIL.
 *
 * @package ThemePlate
 */

require __DIR__ . '/export.php';

const PHP_CONSTRAINT = '^8.2';
const NEW_FILES = 'src/Chain/';
// Keys Composer reads only from the root package; a dependency's values are ignored.
const ROOT_ONLY_KEYS = ['config', 'scripts', 'require-dev', 'autoload-dev', 'minimum-stability', 'prefer-stable'];
// Shipped files allowed to differ from the base tag, each pinned to its Git blob so any later edit still fails.
const EXCEPTED_FILES = [
    'src/Foundation/AbstractLicenser.php' => '48f869eda41506c238092428bc33bcfe2bacb94f',
    'src/Helpers/WalletHelper.php' => '53471ae36afb020ba6fe78c3d68a52cc2bb9f396',
    'src/Traits/HasLicense.php' => 'ad3d335c04c00644737d1276ac5b4bbda5ee01b9',
];

$root = dirname(__DIR__);
$base = $argv[1] ?? 'v2.19.6';
$failed = false;

$check = static function (string $name, callable $test) use (&$failed): void {
    try {
        $result = $test();
        echo 'PASS ', $name, ': ', $result, PHP_EOL;
    } catch (Throwable $error) {
        $failed = true;
        echo 'FAIL ', $name, ': ', $error->getMessage(), PHP_EOL;
    }
};

$baseBlobs = cardanopress_dev_export_blobs($root, $base);
$headBlobs = cardanopress_dev_export_blobs($root);

$check('shipped files', static function () use ($baseBlobs, $headBlobs, $base): string {
    $removed = array_keys(array_diff_key($baseBlobs, $headBlobs));
    $added = array_keys(array_diff_key($headBlobs, $baseBlobs));
    $changed = array_keys(array_diff_assoc(array_intersect_key($headBlobs, $baseBlobs), $baseBlobs));
    $outside = array_filter(
        $added,
        static fn (string $path): bool => 0 !== strncmp($path, NEW_FILES, strlen(NEW_FILES))
    );
    $changedOther = array_values(array_diff($changed, ['composer.json'], array_keys(EXCEPTED_FILES)));
    $problems = [];

    foreach (EXCEPTED_FILES as $path => $blob) {
        if ($blob !== ($headBlobs[$path] ?? null)) {
            $problems[] = 'excepted ' . $path . ' is not blob ' . $blob;
        }
    }

    if ([] !== $removed) {
        $problems[] = 'removed ' . implode(', ', $removed);
    }

    if ([] !== $changedOther) {
        $problems[] = 'changed ' . implode(', ', $changedOther);
    }

    if ([] !== $outside) {
        $problems[] = 'added outside ' . NEW_FILES . ': ' . implode(', ', $outside);
    }

    if ([] !== $problems) {
        throw new RuntimeException(implode('; ', $problems));
    }

    return sprintf(
        '%d files as in %s, %d as excepted, %d added under %s%s',
        count($baseBlobs) - count($changed),
        $base,
        count(EXCEPTED_FILES),
        count($added),
        NEW_FILES,
        in_array('composer.json', $changed, true) ? ', composer.json changed (checked next)' : ''
    );
});

$check('composer.json', static function () use ($root, $base): string {
    $decode = static function (string $json): array {
        $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        if (! is_array($data)) {
            throw new RuntimeException('composer.json is not an object');
        }

        return $data;
    };
    $before = $decode(cardanopress_dev_run($root, ['git', 'show', $base . ':composer.json']));
    $after = $decode((string) file_get_contents($root . '/composer.json'));

    if (PHP_CONSTRAINT !== ($after['require']['php'] ?? null)) {
        throw new RuntimeException('require.php is ' . json_encode($after['require']['php'] ?? null));
    }

    foreach ([&$before, &$after] as &$data) {
        unset($data['require']['php']);

        foreach (ROOT_ONLY_KEYS as $key) {
            unset($data[$key]);
        }
    }

    unset($data);

    if ($before !== $after) {
        throw new RuntimeException('differs from ' . $base . ' beyond require.php and root-only keys');
    }

    return 'as in ' . $base . ' apart from require.php ' . PHP_CONSTRAINT . ' and root-only keys';
});

$check('2.x api', static function () use ($root, $base): string {
    $target = $root . '/.cache/frozen/' . $base;

    cardanopress_dev_remove($target);
    cardanopress_dev_export_to($root, $base, $target);

    $dump = static function (string $from) use ($root): string {
        return cardanopress_dev_run($root, [PHP_BINARY, __DIR__ . '/surface.php', $from]);
    };
    $before = json_decode($dump($target), true, 512, JSON_THROW_ON_ERROR);
    $after = json_decode($dump($root), true, 512, JSON_THROW_ON_ERROR);

    if (! is_array($before) || ! is_array($after) || [] === $before) {
        throw new RuntimeException('bin/surface.php printed no classes');
    }

    $differ = [];

    foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $class) {
        if (($before[$class] ?? null) !== ($after[$class] ?? null)) {
            $differ[] = $class;
        }
    }

    if ([] !== $differ) {
        throw new RuntimeException('differs from ' . $base . ': ' . implode(', ', $differ));
    }

    return count($after) . ' classes, interfaces and traits as in ' . $base;
});

exit($failed ? 1 : 0);
