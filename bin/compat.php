<?php

/**
 * Runs PHPCompatibilityWP for PHP 7.4 and later over the bundle (dependencies/) and compares the
 * findings with the ones v2.19.2 already had. `composer run lint` covers src/ and index.php.
 *
 * Usage: php bin/compat.php
 *
 * Fails on any error, and on any warning that is not in the baseline or a baseline warning that
 * is gone (the bundle is frozen for 3.x, so either means it changed).
 *
 * PHPCompatibility 9.3.5 does not know PHP 8 syntax: the PHP 7.4 parse in bin/smoke.php is the
 * gate for that. This check catches the PHP 7.x and 5.x issues it does know.
 *
 * @package ThemePlate
 */

require __DIR__ . '/export.php';

// v2.19.2, measured: "each" is a Guzzle method name, "resource" a ThemePlate namespace part.
const BASELINE = [
    'dependencies/GuzzleHttp/Promise/Utils.php:155 PHPCompatibility.FunctionUse.RemovedFunctions.eachDeprecated',
    'dependencies/GuzzleHttp/Promise/Utils.php:213 PHPCompatibility.FunctionUse.RemovedFunctions.eachDeprecated',
    'dependencies/GuzzleHttp/Promise/Utils.php:273 PHPCompatibility.FunctionUse.RemovedFunctions.eachDeprecated',
    'dependencies/ThemePlate/Resource/Handler.php:10 PHPCompatibility.Keywords.ForbiddenNamesAsDeclared.resourceFound',
    'dependencies/ThemePlate/Resource/Helper.php:10 PHPCompatibility.Keywords.ForbiddenNamesAsDeclared.resourceFound',
    'dependencies/ThemePlate/Resource/Item.php:10 PHPCompatibility.Keywords.ForbiddenNamesAsDeclared.resourceFound',
];

$root = dirname(__DIR__);
$output = cardanopress_dev_run($root, [
    PHP_BINARY,
    'vendor/bin/phpcs',
    '--standard=PHPCompatibilityWP',
    '--runtime-set',
    'testVersion',
    '7.4-',
    '--extensions=php',
    '--report=json',
    '--basepath=.',
    '-q',
    'dependencies',
], '', false);
$report = json_decode($output, true);

if (! is_array($report) || ! isset($report['totals'], $report['files'])) {
    fwrite(STDERR, 'FAIL compat: phpcs printed no JSON report: ' . $output . PHP_EOL);
    exit(1);
}

$errors = [];
$warnings = [];

foreach ($report['files'] as $file => $result) {
    foreach ($result['messages'] as $message) {
        $finding = $file . ':' . $message['line'] . ' ' . $message['source'];

        if ('ERROR' === $message['type']) {
            $errors[] = $finding;
        } else {
            $warnings[] = $finding;
        }
    }
}

sort($warnings);
$new = array_diff($warnings, BASELINE);
$gone = array_diff(BASELINE, $warnings);

if ([] !== $errors || [] !== $new || [] !== $gone) {
    $findings = ['errors' => $errors, 'new' => array_values($new), 'gone' => array_values($gone)];

    echo 'FAIL compat: ', json_encode($findings, JSON_PRETTY_PRINT), PHP_EOL;
    exit(1);
}

echo 'PASS compat: ', count($report['files']), ' bundle files, 0 errors, the ', count(BASELINE), ' v2.19.2 warnings';
echo PHP_EOL;
