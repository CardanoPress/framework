<?php

/**
 * Prepares a consumer package that installs this framework the way CardanoPress plugins do.
 *
 * Usage: php bin/consumer.php [<package-root>]
 *
 * Copies the files a release archive ships (tracked files without `export-ignore`, with their
 * working-tree contents) to <package-root>/.cache/consumer/framework/, and writes a consumer
 * composer.json that requires them through a path repository next to the Jetpack autoloader
 * version every CardanoPress plugin bundles. `composer run consumer` then installs it and dumps
 * an authoritative classmap, which gives bin/smoke.php real Jetpack manifests to load through.
 *
 * @package ThemePlate
 */

require __DIR__ . '/export.php';

const JETPACK_AUTOLOADER = '6.0.4';
const FRAMEWORK_LABEL = '0.0.0';

$root = realpath($argv[1] ?? dirname(__DIR__));

if (false === $root || ! is_file($root . '/composer.json')) {
    fwrite(STDERR, 'not a package root: ' . ($argv[1] ?? dirname(__DIR__)) . PHP_EOL);
    exit(1);
}

$target = $root . '/.cache/consumer';
$copy = $target . '/framework';
$copied = 0;

cardanopress_dev_remove($target);

foreach (cardanopress_dev_export_paths($root) as $file) {
    if (! is_file($root . '/' . $file)) {
        continue;
    }

    $destination = $copy . '/' . $file;

    if (! is_dir(dirname($destination))) {
        mkdir(dirname($destination), 0777, true);
    }

    copy($root . '/' . $file, $destination);
    $copied++;
}

$framework = json_decode((string) file_get_contents($root . '/composer.json'), true);
$consumer = [
    'name' => 'cardanopress/smoke-consumer',
    'description' => 'Throwaway consumer for bin/smoke.php',
    'license' => 'GPL-2.0-only',
    'repositories' => [
        [
            'type' => 'path',
            'url' => 'framework',
            'options' => [
                'symlink' => false,
                'versions' => [$framework['name'] => FRAMEWORK_LABEL],
            ],
        ],
    ],
    'require' => [
        'automattic/jetpack-autoloader' => JETPACK_AUTOLOADER,
        $framework['name'] => FRAMEWORK_LABEL,
    ],
    'config' => [
        'platform' => $framework['config']['platform'] ?? [],
        'optimize-autoloader' => true,
        'allow-plugins' => ['automattic/jetpack-autoloader' => true],
    ],
];

file_put_contents(
    $target . '/composer.json',
    json_encode($consumer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL
);

echo 'copied ', $copied, ' files to ', $copy, PHP_EOL;
