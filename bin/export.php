<?php

/**
 * Lists and reads the files a release archive ships: tracked files without `export-ignore`.
 * Functions only; bin/consumer.php, bin/frozen.php and bin/surface.php include it.
 *
 * @package ThemePlate
 */

/**
 * @param string[] $command
 * @param bool     $check   Throw when the command exits non-zero.
 */
function cardanopress_dev_run(string $root, array $command, string $input = '', bool $check = true): string
{
    $process = proc_open(
        implode(' ', array_map('escapeshellarg', $command)),
        [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
        $pipes,
        $root
    );

    if (! is_resource($process)) {
        throw new RuntimeException('cannot run ' . implode(' ', $command));
    }

    fwrite($pipes[0], $input);
    fclose($pipes[0]);
    $output = (string) stream_get_contents($pipes[1]);
    $error = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    if (0 !== proc_close($process) && $check) {
        throw new RuntimeException(implode(' ', $command) . ' failed: ' . trim($error));
    }

    return $output;
}

/**
 * The paths a release archive of $ref ships; without $ref, of the working tree (index paths,
 * working-tree .gitattributes), which is what bin/consumer.php copies.
 *
 * @return string[]
 */
function cardanopress_dev_export_paths(string $root, ?string $ref = null): array
{
    if (null === $ref) {
        $paths = array_values(array_filter(explode("\0", cardanopress_dev_run($root, ['git', 'ls-files', '-z']))));
        $source = [];
    } else {
        $paths = [];
        $source = ['--source=' . $ref];

        $tree = cardanopress_dev_run($root, ['git', 'ls-tree', '-r', '-z', '--full-tree', $ref]);

        foreach (explode("\0", $tree) as $line) {
            // <mode> SP <type> SP <object> TAB <path>
            if ('' !== $line && ' blob ' === substr($line, 6, 6)) {
                $paths[] = substr($line, (int) strpos($line, "\t") + 1);
            }
        }
    }

    // git archive leaves out a directory's whole tree when the directory itself is export-ignored
    // (`/bin export-ignore`), so ask about every ancestor directory as well.
    $queries = [];

    foreach ($paths as $path) {
        for ($at = $path; '.' !== $at; $at = dirname($at)) {
            $queries[$at] = true;
        }
    }

    $command = array_merge(['git', 'check-attr', '-z', '--stdin'], $source, ['export-ignore']);
    $attributes = explode("\0", cardanopress_dev_run($root, $command, implode("\0", array_keys($queries))));
    $ignored = [];

    // -z output is path, attribute, value triplets.
    for ($i = 0; $i + 2 < count($attributes); $i += 3) {
        if ('set' === $attributes[$i + 2]) {
            $ignored[$attributes[$i]] = true;
        }
    }

    return array_values(array_filter($paths, static function (string $path) use ($ignored): bool {
        for ($at = $path; '.' !== $at; $at = dirname($at)) {
            if (isset($ignored[$at])) {
                return false;
            }
        }

        return true;
    }));
}

/**
 * Git blob ids of the shipped files: at $ref, or of the working-tree contents without it.
 * A shipped path missing from the working tree is left out.
 *
 * @return array<string, string> path => blob id
 */
function cardanopress_dev_export_blobs(string $root, ?string $ref = null): array
{
    $paths = cardanopress_dev_export_paths($root, $ref);

    if (null === $ref) {
        $paths = array_values(array_filter($paths, static fn (string $path): bool => is_file($root . '/' . $path)));
        $input = implode("\n", $paths) . "\n";
        $ids = explode("\n", trim(cardanopress_dev_run($root, ['git', 'hash-object', '--stdin-paths'], $input)));
    } else {
        $input = implode("\n", array_map(static fn (string $path): string => $ref . ':' . $path, $paths)) . "\n";
        $ids = array_map(
            static fn (string $line): string => (string) strtok($line, ' '),
            explode("\n", trim(cardanopress_dev_run($root, ['git', 'cat-file', '--batch-check'], $input)))
        );
    }

    if ([] === $paths) {
        return [];
    }

    return array_combine($paths, $ids);
}

/**
 * Writes the files a release archive of $ref ships to $target.
 *
 * @return int files written
 */
function cardanopress_dev_export_to(string $root, string $ref, string $target): int
{
    $paths = cardanopress_dev_export_paths($root, $ref);
    $input = implode("\n", array_map(static fn (string $path): string => $ref . ':' . $path, $paths)) . "\n";
    $batch = cardanopress_dev_run($root, ['git', 'cat-file', '--batch'], $input);
    $offset = 0;

    foreach ($paths as $path) {
        // <object> SP <type> SP <size> LF <contents> LF
        $header = (int) strpos($batch, "\n", $offset);
        $size = (int) substr($batch, (int) strrpos(substr($batch, $offset, $header - $offset), ' ') + $offset + 1);
        $file = $target . '/' . $path;

        if (! is_dir(dirname($file))) {
            mkdir(dirname($file), 0777, true);
        }

        file_put_contents($file, substr($batch, $header + 1, $size));
        $offset = $header + 1 + $size + 1;
    }

    return count($paths);
}

function cardanopress_dev_remove(string $path): void
{
    if (is_dir($path) && ! is_link($path)) {
        foreach ((array) scandir($path) as $entry) {
            if ('.' !== $entry && '..' !== $entry) {
                cardanopress_dev_remove($path . '/' . $entry);
            }
        }

        rmdir($path);
    } elseif (file_exists($path) || is_link($path)) {
        unlink($path);
    }
}
