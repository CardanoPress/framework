<?php // phpcs:ignore PSR1.Files.SideEffects.FoundWithSymbols

/**
 * Release smoke check: loads the shipped bundle the way a site does, through real Jetpack
 * autoloader manifests, and checks it.
 *
 * Usage: php bin/smoke.php [<package-root>]
 *
 * <package-root> holds src/ and dependencies/ and defaults to this repo. Its consumer package
 * (<package-root>/.cache/consumer, built by `composer run consumer`) installs the framework
 * next to the Jetpack autoloader every CardanoPress plugin bundles; this script loads only
 * that package's vendor/autoload_packages.php, never this repo's vendor/autoload.php. It prints
 * one line per check (PASS, FAIL or SKIP) and exits non-zero when any check fails, when PHP
 * reports an error, or when the script dies before its last check.
 *
 * @package ThemePlate
 */

use CardanoPress\Chain\ChainClient;
use CardanoPress\Chain\Network;
use CardanoPress\Clients\BlockfrostClient;
use CardanoPress\Dependencies\GuzzleHttp\Client;
use CardanoPress\Dependencies\GuzzleHttp\Handler\MockHandler;
use CardanoPress\Dependencies\GuzzleHttp\HandlerStack;
use CardanoPress\Dependencies\GuzzleHttp\Middleware;
use CardanoPress\Dependencies\GuzzleHttp\Psr7\Response;
use CardanoPress\Dependencies\GuzzleHttp\RetryMiddleware;
use CardanoPress\Dependencies\Psr\Http\Message\RequestInterface;
use CardanoPress\Dependencies\Psr\Log\NullLogger;
use CardanoPress\Foundation\AbstractBlockfrost;
use CardanoPress\Helpers\NumberHelper;
use CardanoPress\Helpers\WalletHelper;

$repoRoot = (string) realpath(dirname(__DIR__));
$root = realpath($argv[1] ?? $repoRoot);
$failed = false;
/** @var bool $finished set by the last line; the shutdown hook reads it through the reference */
$finished = false;
$errors = [];

// Fatal and parse errors never reach a catch block in this script; report them on the way out.
register_shutdown_function(static function () use (&$finished): void {
    if ($finished) {
        return;
    }

    $error = error_get_last();

    echo 'FAIL fatal: ', null === $error
        ? 'the script stopped before its last check'
        : $error['message'] . ' in ' . $error['file'] . ':' . $error['line'], PHP_EOL;

    exit(1);
});

set_error_handler(static function (int $level, string $message, string $file = '', int $line = 0) use (&$errors): bool {
    // Respect the @ operator, which the bundle uses for trigger_deprecation().
    if (0 === (error_reporting() & $level)) {
        return false;
    }

    $errors[] = $message . ' in ' . $file . ':' . $line;

    return true;
});

$check = static function (string $name, callable $run) use (&$failed): void {
    try {
        $detail = $run();
        echo 'PASS ', $name, ': ', $detail, PHP_EOL;
    } catch (Throwable $error) {
        $failed = true;
        echo 'FAIL ', $name, ': ', get_class($error), ': ', $error->getMessage(), PHP_EOL;
    }
};

$skip = static function (string $name, string $reason): void {
    echo 'SKIP ', $name, ': ', $reason, PHP_EOL;
};

// PHPStan reads PHP_VERSION_ID as the configured platform's range; the checks below also run on 7.4.
$phpBelow = static function (string $version): bool {
    return version_compare(PHP_VERSION, $version, '<');
};

$readJson = static function (string $file): array {
    $content = is_file($file) ? file_get_contents($file) : false;

    if (false === $content) {
        throw new RuntimeException('cannot read ' . $file);
    }

    $data = json_decode($content, true, 512, JSON_THROW_ON_ERROR);

    if (! is_array($data)) {
        throw new RuntimeException($file . ' does not hold a JSON object');
    }

    return $data;
};

if (false === $root || ! is_dir($root . '/src') || ! is_dir($root . '/dependencies')) {
    $finished = true;
    echo 'FAIL package root: ', $argv[1] ?? $repoRoot, ' does not hold src/ and dependencies/', PHP_EOL;
    exit(1);
}

$consumer = $root . '/.cache/consumer/';
$wordpress = $repoRoot . '/.cache/wordpress/';
// Files that may load besides the consumer package: WordPress's hook API and the stand-ins.
$scaffold = [$wordpress . 'wp-includes/', __DIR__ . '/smoke-wordpress.php', __FILE__];
$outsideConsumer = static function (string $file) use ($consumer, $scaffold): bool {
    foreach (array_merge([$consumer], $scaffold) as $prefix) {
        if (0 === strncmp($file, $prefix, strlen($prefix))) {
            return false;
        }
    }

    return true;
};
$copy = $consumer . 'vendor/cardanopress/framework/';
$dependencies = $copy . 'dependencies/';
$chain = $copy . 'src/Chain/';
$bundledFunction = static function (string $function) use ($dependencies): bool {
    $file = function_exists($function) ? (string) (new ReflectionFunction($function))->getFileName() : '';

    return 0 === strncmp($file, $dependencies, strlen($dependencies));
};

/**
 * Files under a directory, relative to it, skipping Composer's own folders in dependencies/.
 *
 * @return string[]
 */
$filesUnder = static function (string $dir): array {
    $files = [];

    if (! is_dir($dir)) {
        return $files;
    }

    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));

    foreach ($iterator as $file) {
        $relative = substr($file->getPathname(), strlen($dir));

        if ($file->isFile() && 0 !== strncmp($relative, 'vendor/', 7)) {
            $files[] = $relative;
        }
    }

    sort($files);

    return $files;
};

// Every PHP file that must run on PHP 7.4: all of the copy except src/Chain/.
$legacyFiles = static function () use ($copy, $filesUnder): array {
    $files = [];

    foreach (['src/', 'dependencies/'] as $dir) {
        foreach ($filesUnder($copy . $dir) as $file) {
            if ('.php' === substr($file, -4) && 0 !== strncmp($dir . $file, 'src/Chain/', 10)) {
                $files[] = $dir . $file;
            }
        }
    }

    $files[] = 'index.php';

    return $files;
};

$attempts = [];

$check('jetpack manifest', static function () use ($consumer, $copy, $wordpress, $readJson, &$attempts): string {
    $loader = $consumer . 'vendor/autoload_packages.php';

    if (! is_file($wordpress . 'wp-includes/plugin.php')) {
        throw new RuntimeException($wordpress . ' is missing, run `composer run setup -- --db-creation=false` first');
    }

    if (! is_file($loader)) {
        throw new RuntimeException($loader . ' is missing, run `composer run consumer` first');
    }

    $versions = [];

    foreach ($readJson($consumer . 'vendor/composer/installed.json')['packages'] ?? [] as $package) {
        $versions[$package['name']] = $package['version_normalized'] ?? $package['version'];
    }

    if ('6.0.4.0' !== ($versions['automattic/jetpack-autoloader'] ?? null)) {
        throw new RuntimeException('the consumer installed Jetpack autoloader ' . json_encode($versions));
    }

    // The Jetpack autoloader runs inside WordPress: give it the hook API, path constants and the
    // stand-ins it calls. The consumer package sits where a plugin would, under WP_PLUGIN_DIR.
    define('ABSPATH', $wordpress);
    define('WP_CONTENT_DIR', $wordpress . 'wp-content');
    define('WP_PLUGIN_DIR', dirname($consumer));
    define('WPMU_PLUGIN_DIR', WP_CONTENT_DIR . '/mu-plugins');
    require_once $wordpress . 'wp-includes/plugin.php';
    require_once __DIR__ . '/smoke-wordpress.php';
    require_once $loader;

    // Log every class the autoloaders are asked for, including loads that fail and get caught.
    spl_autoload_register(static function (string $class) use (&$attempts): void {
        $attempts[] = $class;
    }, true, true);

    $file = (string) (new ReflectionClass(BlockfrostClient::class))->getFileName();

    if (realpath($copy . 'src/Clients/BlockfrostClient.php') !== $file) {
        throw new RuntimeException('BlockfrostClient loaded from ' . $file);
    }

    $compatibility = realpath($copy . 'dependencies/compatibility.php');

    if (! in_array($compatibility, get_included_files(), true)) {
        throw new RuntimeException('the filemap did not include dependencies/compatibility.php');
    }

    return 'Jetpack autoloader 6.0.4 manifests, BlockfrostClient and compatibility.php from the installed copy';
});

$check('consumer copy current', static function () use ($root, $copy, $filesUnder): string {
    $compared = 0;
    $stale = [];

    foreach (['src/', 'dependencies/'] as $dir) {
        $theirs = $filesUnder($copy . $dir);
        $ours = array_diff($filesUnder($root . '/' . $dir), ['composer.json', 'composer.lock']);

        foreach (array_merge(array_diff($ours, $theirs), array_diff($theirs, $ours)) as $file) {
            $stale[] = $dir . $file;
        }

        foreach (array_intersect($ours, $theirs) as $file) {
            $compared++;

            if (sha1_file($root . '/' . $dir . $file) !== sha1_file($copy . $dir . $file)) {
                $stale[] = $dir . $file;
            }
        }
    }

    if ([] !== $stale) {
        throw new RuntimeException('run `composer run consumer` again, these differ: ' . implode(', ', $stale));
    }

    return $compared . ' files under src/ and dependencies/ match the installed copy';
});

$check('client retry', static function (): string {
    if ((new ReflectionMethod(BlockfrostClient::class, '__construct'))->getNumberOfParameters() < 2) {
        throw new RuntimeException('BlockfrostClient takes no handler stack, so its requests cannot be mocked');
    }

    $mock = new MockHandler([new Response(429), new Response(200, [], '{"smoke":true}')]);
    $result = (new BlockfrostClient('preprodsmoke', new HandlerStack($mock)))->request('GET', 'health');

    if (200 !== $result['status_code'] || ['smoke' => true] !== $result['data'] || 0 !== $mock->count()) {
        throw new RuntimeException('expected a retried 200 with the mocked body, got ' . json_encode($result));
    }

    return '429 without Retry-After, then 200 through the retry middleware';
});

$check('trigger_deprecation', static function () use ($bundledFunction): string {
    // Called directly so a missing shim fails even when src/ no longer reaches it.
    $delay = RetryMiddleware::exponentialDelay(1);

    if (1000 !== $delay) {
        throw new RuntimeException('RetryMiddleware::exponentialDelay(1) returned ' . $delay . ', expected 1000');
    }

    if (! $bundledFunction('trigger_deprecation')) {
        throw new RuntimeException('trigger_deprecation() is not defined by a file under dependencies/');
    }

    return 'RetryMiddleware::exponentialDelay() ran on the bundled trigger_deprecation()';
});

$check('polyfill-php80', static function () use ($bundledFunction, $phpBelow): string {
    $probes = [
        'str_ends_with' => [['smoke.php', '.php'], true],
        'get_debug_type' => [[1.5], 'float'],
    ];
    $missing = [];

    foreach ($probes as $function => [$arguments, $expected]) {
        $native = function_exists($function) && (new ReflectionFunction($function))->isInternal();

        if (! $native && ! $bundledFunction($function)) {
            $missing[] = $function . '()';
        } elseif ($expected !== $function(...$arguments)) {
            throw new RuntimeException($function . '() returned a wrong result');
        }
    }

    if ([] !== $missing) {
        throw new RuntimeException('undefined or not from the bundle: ' . implode(', ', $missing));
    }

    return $phpBelow('8.0') ? 'bundled polyfill loaded' : 'native on PHP ' . PHP_VERSION;
});

// Mozart drops Composer "files" autoloads, so each one is either loaded by compatibility.php,
// has every function it defines provided by the bundle, or is listed here as unreachable.
$filesProvide = [
    'symfony/deprecation-contracts' => ['trigger_deprecation'],
];
$filesExempt = [
    'guzzlehttp/guzzle' => 'functions_include.php only holds deprecated namespaced functions; nothing calls them',
    'ralouphie/getallheaders' => 'only Psr7\ServerRequest::fromGlobals() reaches getallheaders(), and nothing calls it',
    'themeplate/cache' => 'the ThemePlate\Cache facade is not bundled, and nothing calls it',
    'themeplate/enqueue' => 'the ThemePlate\Enqueue facade is not bundled, and nothing calls it',
    'themeplate/resource' => 'the ThemePlate\Resource facade is not bundled, and nothing calls it',
];

$packages = [];

$check('bundle lock', static function () use ($readJson, $root, &$packages): string {
    // Release archives leave the lock out, so it comes from the package root, not the copy.
    $packages = $readJson($root . '/dependencies/composer.lock')['packages'] ?? [];

    if (! is_array($packages) || [] === $packages) {
        throw new RuntimeException('dependencies/composer.lock lists no packages');
    }

    return count($packages) . ' packages in dependencies/composer.lock';
});

foreach ($packages as $package) {
    $autoload = $package['autoload'] ?? [];

    if ([] === ($autoload['files'] ?? [])) {
        continue;
    }

    $name = $package['name'];

    $check('files autoload ' . $name, static function () use (
        $name,
        $autoload,
        $dependencies,
        $bundledFunction,
        $filesProvide,
        $filesExempt
    ): string {
        $included = get_included_files();
        $unloaded = [];

        foreach ($autoload['files'] as $file) {
            foreach ($autoload['psr-4'] ?? [] as $prefix => $dirs) {
                foreach ((array) $dirs as $dir) {
                    $dir = '' === $dir ? '' : rtrim($dir, '/') . '/';

                    if (0 === strncmp($file, $dir, strlen($dir))) {
                        $copy = realpath($dependencies . strtr($prefix, '\\', '/') . substr($file, strlen($dir)));

                        if (false !== $copy && in_array($copy, $included, true)) {
                            continue 3;
                        }
                    }
                }
            }

            $unloaded[] = $file;
        }

        if ([] === $unloaded) {
            return 'bundled copy loaded by compatibility.php';
        }

        if (isset($filesProvide[$name])) {
            foreach ($filesProvide[$name] as $function) {
                if (! $bundledFunction($function)) {
                    throw new RuntimeException($function . '() is not defined by a file under dependencies/');
                }
            }

            return 'bundle defines ' . implode('(), ', $filesProvide[$name]) . '()';
        }

        if (isset($filesExempt[$name])) {
            return 'exempt, ' . $filesExempt[$name];
        }

        throw new RuntimeException(implode(', ', $unloaded) . ' is not loaded by compatibility.php, and not exempt');
    });
}

/**
 * Significant tokens, with each name joined into one T_NAME token as PHP 8 does,
 * so PHP 7.4 and 8 scan alike. Attributes are dropped; PHP 7.4 reads them as comments.
 *
 * @return array<int, array{0: string, 1: string, 2: int}>
 */
$tokenize = static function (string $code): array {
    $tokens = [];
    $attribute = 0;
    // PHP 8.1+ reads readonly() as a keyword, while WordPress defines it as a function.
    $names = ['T_STRING', 'T_NAME_QUALIFIED', 'T_NAME_FULLY_QUALIFIED', 'T_NAME_RELATIVE', 'T_READONLY'];

    foreach (token_get_all($code) as $token) {
        [$type, $text, $line] = is_array($token) ? [token_name($token[0]), $token[1], $token[2]] : [$token, $token, 0];

        if (in_array($type, ['T_WHITESPACE', 'T_COMMENT', 'T_DOC_COMMENT'], true)) {
            continue;
        }

        if ($attribute > 0 || 'T_ATTRIBUTE' === $type) {
            $attribute += ('[' === $type || 'T_ATTRIBUTE' === $type) - (']' === $type);

            continue;
        }

        if (in_array($type, $names, true)) {
            $type = 'T_NAME';
        }

        $last = end($tokens);
        $joins = false !== $last && (
            ('T_NAME' === $type && 'T_NS_SEPARATOR' === $last[0])
            || ('T_NS_SEPARATOR' === $type && in_array($last[0], ['T_NAME', 'T_NAMESPACE'], true))
        );

        if ($joins) {
            array_pop($tokens);
            $tokens[] = ['T_NS_SEPARATOR' === $type ? 'T_NS_SEPARATOR' : 'T_NAME', $last[1] . $text, $last[2] ?: $line];
        } else {
            $tokens[] = [$type, $text, $line];
        }
    }

    return $tokens;
};

/**
 * Functions a file declares outside classes, and the global functions it calls, by line.
 *
 * @return array{0: string[], 1: array<string, array{0: string[], 1: int}>}
 */
$scan = static function (string $code) use ($tokenize): array {
    $tokens = $tokenize($code);
    $declared = [];
    $calls = [];
    $namespace = '';
    $imports = [];
    $depth = 0;
    $classDepths = [];
    $classPending = false;
    $memberAccess = ['T_OBJECT_OPERATOR', 'T_NULLSAFE_OBJECT_OPERATOR', 'T_DOUBLE_COLON', 'T_NEW'];

    foreach ($tokens as $index => [$type, $text, $line]) {
        $previous = $tokens[$index - 1][0] ?? '';
        $next = $tokens[$index + 1][0] ?? '';

        if (in_array($type, ['T_CLASS', 'T_INTERFACE', 'T_TRAIT', 'T_ENUM'], true) && 'T_DOUBLE_COLON' !== $previous) {
            $classPending = true;
        } elseif (in_array($type, ['{', 'T_CURLY_OPEN', 'T_DOLLAR_OPEN_CURLY_BRACES'], true)) {
            if ($classPending) {
                $classDepths[] = $depth;
                $classPending = false;
            }

            $depth++;
        } elseif ('}' === $type) {
            $depth--;

            if (end($classDepths) === $depth) {
                array_pop($classDepths);
            }
        } elseif ('T_NAMESPACE' === $type && 'T_NAME' === $next) {
            $namespace = $tokens[$index + 1][1] . '\\';
            $imports = [];
        } elseif ('T_USE' === $type && 'T_FUNCTION' === $next) {
            for ($i = $index + 2; isset($tokens[$i]) && ';' !== $tokens[$i][0]; $i++) {
                if ('T_NAME' === $tokens[$i][0] && 'T_AS' !== ($tokens[$i + 1][0] ?? '')) {
                    $imported = 'T_AS' === $tokens[$i - 1][0] ? $tokens[$i - 2][1] : $tokens[$i][1];
                    $alias = substr((string) strrchr('\\' . $tokens[$i][1], '\\'), 1);
                    $imports[strtolower($alias)] = ltrim($imported, '\\');
                }
            }
        } elseif ('T_NAME' === $type && '(' === $next) {
            $before = '&' === $previous ? ($tokens[$index - 2][0] ?? '') : $previous;

            if ('T_FUNCTION' === $before) {
                if ([] === $classDepths) {
                    $declared[] = strtolower($namespace . $text);
                }
            } elseif (! in_array($previous, $memberAccess, true)) {
                $local = ltrim($text, '\\');

                if (false !== strpos($local, '\\')) {
                    continue;
                }

                $candidates = '\\' === $text[0] ? [$local] : [$namespace . $local, $local];
                $target = $imports[strtolower($local)] ?? null;

                if (null !== $target) {
                    $candidates = [$target];
                    $local = $target;
                }

                $calls[strtolower($local)] = $calls[strtolower($local)] ?? [$candidates, $line];
            }
        }
    }

    return [$declared, $calls];
};

$phpFiles = static function (string $dir): Generator {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));

    foreach ($files as $file) {
        if ($file->isFile() && 'php' === $file->getExtension()) {
            yield $file->getPathname() => (string) file_get_contents($file->getPathname());
        }
    }
};

// Global functions the bundle calls that are undefined after the bundle-only load. Each sits behind
// an extension or function check in its class, or on a path nothing in the framework reaches.
$newRelic = 'Monolog NewRelicHandler checks for the newrelic extension first';
$pcntl = 'Monolog SignalHandler checks for the pcntl extension first';
$sockets = 'Monolog CubeHandler and SyslogUdpHandler check for the sockets extension first';
$callsExempt = [
    'getallheaders' => 'only Psr7\ServerRequest::fromGlobals() calls it, and nothing calls that',
    'idn_to_ascii' => 'Guzzle Utils checks function_exists() first (intl extension)',
    'newrelic_add_custom_parameter' => $newRelic,
    'newrelic_name_transaction' => $newRelic,
    'newrelic_notice_error' => $newRelic,
    'newrelic_set_appname' => $newRelic,
    'pcntl_async_signals' => $pcntl,
    'pcntl_signal' => $pcntl,
    'pcntl_signal_dispatch' => $pcntl,
    'pcntl_signal_get_handler' => $pcntl,
    'pcntl_sigprocmask' => $pcntl,
    'socket_close' => $sockets,
    'socket_connect' => $sockets,
    'socket_create' => $sockets,
    'socket_send' => $sockets,
    'socket_sendto' => $sockets,
    'zend_monitor_custom_event' => 'Monolog ZendMonitorHandler checks function_exists() first',
];

$check('undefined functions', static function () use (
    $repoRoot,
    $copy,
    $chain,
    $scan,
    $phpFiles,
    $callsExempt
): string {
    $wordpress = $repoRoot . '/.cache/wordpress';

    if (! is_dir($wordpress)) {
        throw new RuntimeException($wordpress . ' is missing, run `composer run setup -- --db-creation=false` first');
    }

    $wordpressFunctions = [];

    foreach ($phpFiles($wordpress) as $code) {
        $wordpressFunctions += array_flip($scan($code)[0]);
    }

    $undefined = [];
    $exempted = [];

    // The bundle and every 2.x file under src/; src/Chain/ needs PHP 8.2 and is not checked here.
    $sources = static function () use ($phpFiles, $copy, $chain): Generator {
        yield from $phpFiles($copy . 'dependencies');

        foreach ($phpFiles($copy . 'src') as $file => $code) {
            if (0 !== strncmp($file, $chain, strlen($chain))) {
                yield $file => $code;
            }
        }
    };

    foreach ($sources() as $file => $code) {
        foreach ($scan($code)[1] as $name => [$candidates, $line]) {
            if ([] !== array_filter($candidates, 'function_exists') || isset($wordpressFunctions[$name])) {
                continue;
            }

            if (isset($callsExempt[$name])) {
                $exempted[$name] = true;
            } elseif (! isset($undefined[$name])) {
                $undefined[$name] = $name . ' (' . substr($file, strlen($copy)) . ':' . $line . ')';
            }
        }
    }

    if ([] !== $undefined) {
        ksort($undefined);

        throw new RuntimeException('not defined by PHP, the bundle or WordPress: ' . implode(', ', $undefined));
    }

    return 'none outside the exemptions (' . count($exempted) . ' exempt names called)';
});

$check('php 7.4 syntax', static function () use ($copy, $legacyFiles): string {
    $broken = [];
    $files = $legacyFiles();

    foreach ($files as $file) {
        $output = [];
        exec(escapeshellarg(PHP_BINARY) . ' -n -l ' . escapeshellarg($copy . $file) . ' 2>&1', $output, $code);

        if (0 !== $code) {
            $broken[] = $file . ' (' . trim(implode(' ', $output)) . ')';
        }
    }

    if ([] !== $broken) {
        throw new RuntimeException(
            count($broken) . ' of ' . count($files) . ' do not parse: ' . implode(', ', $broken)
        );
    }

    return count($files) . ' files outside src/Chain/ parse on PHP ' . PHP_VERSION;
});

$blockfrostHosts = [
    'mainnet' => 'https://cardano-mainnet.blockfrost.io/api/v0/',
    'testnet' => 'https://cardano-testnet.blockfrost.io/api/v0/',
    'preprod' => 'https://cardano-preprod.blockfrost.io/api/v0/',
    'preview' => 'https://cardano-preview.blockfrost.io/api/v0/',
];

$check('blockfrost hosts', static function () use ($blockfrostHosts): string {
    // Read at run time: the installed copy's value, not the one the analyser sees in src/.
    if ($blockfrostHosts !== (new ReflectionClass(BlockfrostClient::class))->getConstant('ENDPOINT')) {
        throw new RuntimeException('BlockfrostClient::ENDPOINT changed: ' . json_encode(BlockfrostClient::ENDPOINT));
    }

    // 2.19.5 reads the Network from the key prefix and falls back to mainnet.
    $keys = ['mainnet', 'testnet', 'preprod', 'preview', 'blockfrost'];

    foreach ($keys as $prefix) {
        $key = $prefix . 'SMOKEKEY';
        $mock = new MockHandler([new Response(200, [], '{"smoke":true}')]);
        (new BlockfrostClient($key, new HandlerStack($mock)))->request('GET', 'genesis');
        $request = $mock->getLastRequest();
        $expected = ($blockfrostHosts[$prefix] ?? $blockfrostHosts['mainnet']) . 'genesis';

        if (null === $request || $expected !== (string) $request->getUri()) {
            throw new RuntimeException($key . ' requested ' . (null === $request ? 'nothing' : $request->getUri()));
        }

        if ([$key] !== $request->getHeader('project_id') || $request->hasHeader('dmtr-api-key')) {
            throw new RuntimeException($key . ' sent headers ' . json_encode($request->getHeaders()));
        }
    }

    return count($keys) . ' key prefixes reach the 2.19.5 hosts with the project_id header';
});

$blockfrostClass = null;

$check('2.x callers', static function () use (
    $outsideConsumer,
    $copy,
    $chain,
    $filesUnder,
    &$attempts,
    &$blockfrostClass
): string {
    $names = [];

    foreach ($filesUnder($copy . 'src/') as $file) {
        if ('.php' === substr($file, -4) && 'index.php' !== basename($file) && 0 !== strncmp($file, 'Chain/', 6)) {
            $names[] = 'CardanoPress\\' . strtr(substr($file, 0, -4), '/', '\\');
        }
    }

    // Bundle classes the extensions' current releases use directly.
    $bundle = [
        'ThemePlate\\CPT\\PostType',
        'ThemePlate\\CPT\\Taxonomy',
        'ThemePlate\\Meta\\PostMeta',
        'ThemePlate\\Cache\\CacheManager',
        'ThemePlate\\Process\\Tasks',
        'GuzzleHttp\\Client',
        'GuzzleHttp\\HandlerStack',
        'GuzzleHttp\\Middleware',
        'Psr\\Log\\NullLogger',
        'Monolog\\Logger',
    ];

    foreach ($bundle as $name) {
        $names[] = 'CardanoPress\\Dependencies\\' . $name;
    }

    // Link every class, interface and trait, as declaring a caller's subclass would.
    foreach ($names as $name) {
        if (! class_exists($name) && ! interface_exists($name) && ! trait_exists($name)) {
            throw new RuntimeException($name . ' did not load');
        }
    }

    // The Blockfrost path, shaped like core 1.36.x's Blockfrost and called as the extensions call it.
    $first = new class ('mainnet', new NullLogger()) extends AbstractBlockfrost {
        /** @var array<string, string> */
        protected static array $projectIds = [
            'mainnet' => '',
            'testnet' => '',
        ];

        protected function initialize(): void
        {
        }

        public static function useProjectIds(string $mainnet, string $testnet): void
        {
            self::$projectIds['mainnet'] = $mainnet;
            self::$projectIds['testnet'] = $testnet;
        }

        public static function getProjectId(string $network): string
        {
            return self::$projectIds[$network] ?? '';
        }

        public static function isReady(string $network): bool
        {
            return '' !== self::getProjectId($network);
        }
    };
    $class = get_class($first);
    $blockfrostClass = $class;

    $class::useProjectIds('mainnetSMOKEKEY', 'preprodSMOKEKEY');

    if (! $class::isReady('testnet')) {
        throw new RuntimeException('isReady(testnet) is false after useProjectIds()');
    }

    $blockfrost = new $class('testnet', new NullLogger());
    $mock = new MockHandler([
        new Response(200, [], '{"network_magic":1}'),
        new Response(404, [], '{"status_code":404,"error":"Not Found","message":"missing"}'),
    ]);
    $blockfrost->setClient(new BlockfrostClient($class::getProjectId('testnet'), new HandlerStack($mock)));
    $genesis = $blockfrost->request('genesis');
    $missing = $blockfrost->request('addresses/addr_test1smoke');

    if (['network_magic' => 1] !== $genesis['data'] || 404 !== $blockfrost->getResponse('status_code')) {
        throw new RuntimeException('unexpected responses: ' . json_encode([$genesis, $missing]));
    }

    $helpers = [
        1.5 === NumberHelper::lovelaceToAda(1500000),
        'testnet' === WalletHelper::getNetworkFromAddress('addr_test1smoke'),
        'mainnet' === WalletHelper::getNetworkFromStake('stake1smoke'),
    ];

    if (in_array(false, $helpers, true)) {
        throw new RuntimeException('a helper returned a wrong result');
    }

    new Client();
    HandlerStack::create();
    Middleware::mapRequest(static fn (RequestInterface $request): RequestInterface => $request);

    $chainAttempts = array_filter($attempts, static function (string $name): bool {
        return 0 === strncmp($name, 'CardanoPress\\Chain\\', 19);
    });
    $missed = array_filter($attempts, static function (string $name): bool {
        return 0 === strncmp($name, 'CardanoPress\\', 13)
            && ! class_exists($name, false) && ! interface_exists($name, false) && ! trait_exists($name, false);
    });
    $outside = array_filter(get_included_files(), $outsideConsumer);
    $fromChain = array_filter(get_included_files(), static function (string $file) use ($chain): bool {
        return 0 === strncmp($file, $chain, strlen($chain));
    });

    if ([] !== $chainAttempts || [] !== $missed || [] !== $outside || [] !== $fromChain) {
        throw new RuntimeException('autoload attempts or includes outside the 2.x files: ' . json_encode([
            'chain attempts' => array_values($chainAttempts),
            'failed attempts' => array_values($missed),
            'outside the consumer' => array_values($outside),
            'src/Chain' => array_values($fromChain),
        ]));
    }

    return count($names) . ' classes linked, the Blockfrost path ran, ' . count($attempts) . ' autoload attempts and '
        . count(get_included_files()) . ' includes, none under src/Chain/';
});

$check('cardanoscan links', static function (): string {
    // Wallets report their non-mainnet side as testnet; the site answers the filter with its Testnet Network.
    $rows = [
        // [wallet network, filter answer (null: nothing hooked), expected link]
        ['testnet', null, 'https://preprod.cardanoscan.io/transaction/abc'],
        ['testnet', 'preview', 'https://preview.cardanoscan.io/transaction/abc'],
        ['testnet', 'preprod', 'https://preprod.cardanoscan.io/transaction/abc'],
        ['testnet', '', 'https://preprod.cardanoscan.io/transaction/abc'],
        ['testnet', 'mainnet', 'https://preprod.cardanoscan.io/transaction/abc'],
        ['TESTNET', 'preview', 'https://preview.cardanoscan.io/transaction/abc'],
        ['mainnet', 'preview', 'https://cardanoscan.io/transaction/abc'],
        ['', 'preview', 'https://cardanoscan.io/transaction/abc'],
        ['preview', 'preprod', 'https://preview.cardanoscan.io/transaction/abc'],
        ['preprod', 'preview', 'https://preprod.cardanoscan.io/transaction/abc'],
    ];

    foreach ($rows as [$wallet, $answer, $expected]) {
        $filter = static function () use ($answer): string {
            return (string) $answer;
        };

        if (null !== $answer) {
            add_filter('cardanopress_testnet_network', $filter);
        }

        try {
            $link = WalletHelper::getCardanoscanLink($wallet, 'transaction/abc');
        } finally {
            remove_filter('cardanopress_testnet_network', $filter);
        }

        if ($expected !== $link) {
            throw new RuntimeException(sprintf(
                '%s with the filter answering %s gave %s, expected %s',
                json_encode($wallet),
                json_encode($answer),
                $link,
                $expected
            ));
        }
    }

    return count($rows) . ' wallet networks and filter answers, none on testnet.cardanoscan.io';
});

if ($phpBelow('8.2')) {
    $skip('chain clients', 'needs PHP 8.2, running ' . PHP_VERSION);
} else {
    $check('chain clients', static function () use ($blockfrostHosts, &$blockfrostClass): string {
        if ((new ReflectionMethod(ChainClient::class, '__construct'))->isPublic()) {
            throw new RuntimeException('ChainClient can be built from any Endpoint');
        }

        $key = 'blockfrostSMOKEKEY';
        $requests = 0;

        foreach (Network::cases() as $network) {
            $expected = [
                'demeter' => [
                    'https://cardano-' . $network->value . '.blockfrost-m1.dmtr.host/api/v0/',
                    'dmtr-api-key',
                ],
                'blockfrost' => [$blockfrostHosts[$network->value], 'project_id'],
            ];

            foreach ($expected as $provider => [$base, $header]) {
                $mock = new MockHandler([new Response(200, [], '{"smoke":true}')]);
                $client = ChainClient::$provider($network, $key, $mock);
                $client->request('GET', 'genesis');
                $request = $mock->getLastRequest();
                $other = 'project_id' === $header ? 'dmtr-api-key' : 'project_id';
                $requests++;

                if (null === $request) {
                    throw new RuntimeException($provider . ' sent no request');
                }

                if ($base . 'genesis' !== (string) $request->getUri()) {
                    throw new RuntimeException($provider . ' ' . $network->value . ' requested ' . $request->getUri());
                }

                if ([$key] !== $request->getHeader($header) || $request->hasHeader($other)) {
                    throw new RuntimeException($provider . ' sent headers ' . json_encode($request->getHeaders()));
                }
            }
        }

        $mock = new MockHandler([new Response(429), new Response(200, [], '{"smoke":true}')]);
        $retried = ChainClient::demeter(Network::Preprod, $key, $mock)->request('GET', 'genesis');

        if (200 !== $retried['status_code'] || 0 !== $mock->count()) {
            throw new RuntimeException('a 429 was not retried: ' . json_encode($retried));
        }

        $mock = new MockHandler([new Response(429), new Response(200, [], '{"smoke":true}')]);
        $once = ChainClient::demeter(Network::Preprod, $key, $mock, 0)->request('GET', 'genesis', ['timeout' => 3]);

        $timeout = $mock->getLastOptions()['timeout'] ?? null;

        if (429 !== $once['status_code'] || 1 !== $mock->count() || 3 !== $timeout) {
            throw new RuntimeException('maxRetries 0 or the request timeout did not apply: ' . json_encode([
                $once,
                $mock->count(),
                $mock->getLastOptions()['timeout'] ?? null,
            ]));
        }

        $mock = new MockHandler([
            new Response(200, [], '{"smoke":true}'),
            new Response(200, [], '{"status_code":402,"error":"Payment Required","message":"over the limit"}'),
            new Response(400, [], '{"status_code":400,"error":"Bad Request","message":"bad ' . $key . '"}'),
        ]);
        $client = ChainClient::demeter(Network::Preview, $key, $mock);
        $client->request('GET', 'genesis');
        $default = $mock->getLastOptions()['timeout'] ?? null;
        $inBody = $client->request('GET', 'blocks/latest');
        $masked = $client->request('GET', 'addresses/x');

        $leaked = false !== strpos((string) json_encode($masked), $key);

        if (10 !== $default || 402 !== $inBody['status_code'] || $leaked) {
            throw new RuntimeException(
                'defaults, in-body errors or masking differ: ' . json_encode([$default, $inBody, $masked])
            );
        }

        if (null === $blockfrostClass) {
            throw new RuntimeException('the 2.x callers check did not leave a Blockfrost subclass');
        }

        $mock = new MockHandler([new Response(200, [], '{"network_magic":2}')]);
        $blockfrost = new $blockfrostClass('testnet', new NullLogger());
        $blockfrost->setClient(ChainClient::demeter(Network::Preview, $key, $mock));

        if (['network_magic' => 2] !== $blockfrost->request('genesis')['data']) {
            throw new RuntimeException('AbstractBlockfrost::setClient() did not take a ChainClient');
        }

        return $requests . ' provider and Network pairs, retries, timeout, in-body errors, masking and setClient()';
    });
}

$check('compile', static function () use ($copy, $chain, $phpFiles, $phpBelow): string {
    // php -l exits 0 on a deprecation, so any output besides the success line fails the file.
    $lint = escapeshellarg(PHP_BINARY) . ' -n -d display_errors=stderr -d error_reporting=-1 -l ';
    // src/Chain/ needs PHP 8.2; below it, the php 7.4 syntax check covers every other file.
    $skipChain = $phpBelow('8.2');
    $compiled = 0;
    $diagnostics = [];

    foreach (['src', 'dependencies'] as $dir) {
        foreach ($phpFiles($copy . $dir) as $file => $code) {
            if ($skipChain && 0 === strncmp($file, $chain, strlen($chain))) {
                continue;
            }

            $output = [];
            exec($lint . escapeshellarg($file) . ' 2>&1', $output, $status);
            $extra = array_filter($output, static function (string $line) use ($file): bool {
                return '' !== trim($line) && 'No syntax errors detected in ' . $file !== $line;
            });
            $compiled++;

            if (0 !== $status || [] !== $extra) {
                $diagnostics[] = substr($file, strlen($copy)) . ': exit ' . $status . ', ' . implode(' ', $extra);
            }
        }
    }

    if ([] !== $diagnostics) {
        throw new RuntimeException(implode('; ', $diagnostics));
    }

    return $compiled . ' files in src/ and dependencies/ compile without diagnostics on PHP ' . PHP_VERSION
        . ($skipChain ? ', src/Chain/ skipped' : '');
});

$check('old core manifest', static function () use ($copy): string {
    // CardanoPress 1.12.0 to 1.28.0 redeclare $vite as private in their Manifest, and a site runs the newest
    // framework copy among its plugins. A clash is a fatal error, so the subclass is declared in a child process.
    $code = <<<'PHP'
        $prefixes = ['CardanoPress\\Dependencies\\' => '/dependencies/', 'CardanoPress\\' => '/src/'];

        spl_autoload_register(static function (string $class) use ($argv, $prefixes): void {
            foreach ($prefixes as $prefix => $dir) {
                if (0 === strncmp($class, $prefix, strlen($prefix))) {
                    require $argv[1] . $dir . strtr(substr($class, strlen($prefix)), '\\', '/') . '.php';

                    return;
                }
            }
        });

        abstract class OldCoreManifest extends CardanoPress\Foundation\AbstractManifest
        {
            private CardanoPress\Dependencies\ThemePlate\Vite $vite;
        }
        PHP;
    $command = escapeshellarg(PHP_BINARY) . ' -n -r ' . escapeshellarg($code) . ' ' . escapeshellarg(rtrim($copy, '/'));
    $output = [];
    exec($command . ' 2>&1', $output, $status);

    if (0 !== $status) {
        throw new RuntimeException(trim(implode(' ', $output)));
    }

    return 'a subclass that declares its own private $vite still loads';
});

$check('process ajax', static function () use ($copy): string {
    // Bots send admin-ajax requests without an action or a nonce, and sites log any diagnostic they raise.
    // The WordPress functions Process calls are stubbed, so they are declared in a child process.
    $code = <<<'PHP'
        use CardanoPress\Dependencies\ThemePlate\Process\Async;
        use CardanoPress\Dependencies\ThemePlate\Process\Tasks;

        spl_autoload_register(static function (string $class) use ($argv): void {
            $prefix = 'CardanoPress\\Dependencies\\';

            if (0 === strncmp($class, $prefix, strlen($prefix))) {
                require $argv[1] . '/dependencies/' . strtr(substr($class, strlen($prefix)), '\\', '/') . '.php';
            }
        });

        function add_action(string $hook): void
        {
            $GLOBALS['hooks'][] = $hook;
        }

        function add_filter(string $hook): void
        {
            $GLOBALS['hooks'][] = $hook;
        }

        function wp_doing_cron(): bool
        {
            return false;
        }

        function wp_doing_ajax(): bool
        {
            return true;
        }

        function wp_verify_nonce(): bool
        {
            return false;
        }

        function wp_die(): void
        {
        }

        error_reporting(E_ALL);
        set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
            echo $message, ' in ', basename($file), ':', $line, PHP_EOL;

            return true;
        });

        $GLOBALS['hooks'] = [];
        $_REQUEST = [];
        new Tasks('smoke');

        if (! in_array('init', $GLOBALS['hooks'], true) || ! in_array('shutdown', $GLOBALS['hooks'], true)) {
            echo 'Tasks did not hook its runner on a request without an action', PHP_EOL;
        }

        $ran = false;
        $async = new Async(static function () use (&$ran): void {
            $ran = true;
        });
        $_REQUEST = ['action' => $async->get_identifier()];
        $async->handle();

        if ($ran) {
            echo 'Async ran its callback without a nonce', PHP_EOL;
        }
        PHP;
    $command = escapeshellarg(PHP_BINARY) . ' -n -r ' . escapeshellarg($code) . ' ' . escapeshellarg(rtrim($copy, '/'));
    $output = [];
    exec($command . ' 2>&1', $output, $status);

    if (0 !== $status || [] !== $output) {
        throw new RuntimeException('exit ' . $status . ', ' . trim(implode('; ', $output)));
    }

    return 'Tasks and Async log nothing on a request without an action or a nonce';
});

$check('included files', static function () use ($repoRoot, $root, $outsideConsumer): string {
    $vendors = array_unique([$repoRoot . '/vendor/', $root . '/vendor/']);
    $loaded = array_filter(get_included_files(), static function (string $file) use ($vendors, $outsideConsumer): bool {
        foreach ($vendors as $vendor) {
            if (0 === strncmp($file, $vendor, strlen($vendor))) {
                return true;
            }
        }

        return $outsideConsumer($file);
    });

    if ([] !== $loaded) {
        throw new RuntimeException('included ' . implode(', ', $loaded));
    }

    return count(get_included_files()) . ' files included: the consumer package, the WordPress hook API, this script';
});

$check('php errors', static function () use (&$errors): string {
    if ([] !== $errors) {
        throw new RuntimeException(count($errors) . ' raised: ' . implode('; ', $errors));
    }

    return 'no warning, notice or deprecation raised';
});

$finished = true;

exit($failed ? 1 : 0);
