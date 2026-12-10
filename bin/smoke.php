<?php

/**
 * Release smoke check: loads only the shipped bundle, the way a site does, and checks it.
 *
 * Usage: php bin/smoke.php [<package-root>]
 *
 * <package-root> holds src/ and dependencies/ and defaults to this repo. The script never
 * loads vendor/autoload.php, prints one line per check and exits non-zero when any fails.
 *
 * @package ThemePlate
 */

use CardanoPress\Clients\BlockfrostClient;
use CardanoPress\Dependencies\GuzzleHttp\Handler\MockHandler;
use CardanoPress\Dependencies\GuzzleHttp\HandlerStack;
use CardanoPress\Dependencies\GuzzleHttp\Psr7\Response;
use CardanoPress\Dependencies\GuzzleHttp\RetryMiddleware;

$repoRoot = (string) realpath(dirname(__DIR__));
$root = realpath($argv[1] ?? $repoRoot);
$failed = false;

$check = static function (string $name, callable $run) use (&$failed): void {
    try {
        $detail = $run();
        echo 'PASS ', $name, ': ', $detail, PHP_EOL;
    } catch (Throwable $error) {
        $failed = true;
        echo 'FAIL ', $name, ': ', $error->getMessage(), PHP_EOL;
    }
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
    echo 'FAIL package root: ', $argv[1] ?? $repoRoot, ' does not hold src/ and dependencies/', PHP_EOL;
    exit(1);
}

$dependencies = realpath($root . '/dependencies') . '/';
$bundledFunction = static function (string $function) use ($dependencies): bool {
    $file = function_exists($function) ? (string) (new ReflectionFunction($function))->getFileName() : '';

    return 0 === strncmp($file, $dependencies, strlen($dependencies));
};

$check('autoload', static function () use ($root, $readJson): string {
    $autoload = $readJson($root . '/composer.json')['autoload'] ?? [];
    $unsupported = array_diff(array_keys($autoload), ['psr-4', 'files']);

    if ([] !== $unsupported) {
        throw new RuntimeException('composer.json autoload has unsupported keys: ' . implode(', ', $unsupported));
    }

    $prefixes = [];

    foreach ($autoload['psr-4'] ?? [] as $prefix => $dirs) {
        foreach ((array) $dirs as $dir) {
            $prefixes[] = [$prefix, $root . '/' . rtrim($dir, '/') . '/'];
        }
    }

    usort($prefixes, static fn (array $a, array $b): int => strlen($b[0]) - strlen($a[0]));
    spl_autoload_register(static function (string $class) use ($prefixes): void {
        foreach ($prefixes as [$prefix, $dir]) {
            $file = $dir . strtr(substr($class, strlen($prefix)), '\\', '/') . '.php';

            if (0 === strncmp($class, $prefix, strlen($prefix)) && is_file($file)) {
                require $file;

                return;
            }
        }
    });

    foreach ($autoload['files'] ?? [] as $file) {
        if (! is_file($root . '/' . $file)) {
            throw new RuntimeException('composer.json autoload file is missing: ' . $file);
        }

        require_once $root . '/' . $file;
    }

    return count($prefixes) . ' PSR-4 prefixes, files: ' . implode(', ', $autoload['files'] ?? []);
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

$check('polyfill-php80', static function () use ($bundledFunction): string {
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

    return PHP_VERSION_ID < 80000 ? 'bundled polyfill loaded' : 'native on PHP ' . PHP_VERSION;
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

$check('bundle lock', static function () use ($readJson, $dependencies, &$packages): string {
    $packages = $readJson($dependencies . 'composer.lock')['packages'] ?? [];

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
    $dependencies,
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

    foreach ($phpFiles($dependencies) as $file => $code) {
        foreach ($scan($code)[1] as $name => [$candidates, $line]) {
            if ([] !== array_filter($candidates, 'function_exists') || isset($wordpressFunctions[$name])) {
                continue;
            }

            if (isset($callsExempt[$name])) {
                $exempted[$name] = true;
            } elseif (! isset($undefined[$name])) {
                $undefined[$name] = $name . ' (' . substr($file, strlen($dependencies)) . ':' . $line . ')';
            }
        }
    }

    if ([] !== $undefined) {
        ksort($undefined);

        throw new RuntimeException('not defined by PHP, the bundle or WordPress: ' . implode(', ', $undefined));
    }

    return 'none outside the exemptions (' . count($exempted) . ' exempt names called)';
});

$check('compile', static function () use ($root, $phpFiles): string {
    // php -l exits 0 on a deprecation, so any output besides the success line fails the file.
    $lint = escapeshellarg(PHP_BINARY) . ' -n -d display_errors=stderr -d error_reporting=-1 -l ';
    $compiled = 0;
    $diagnostics = [];

    foreach (['src', 'dependencies'] as $dir) {
        foreach ($phpFiles($root . '/' . $dir) as $file => $code) {
            $output = [];
            exec($lint . escapeshellarg($file) . ' 2>&1', $output, $status);
            $extra = array_filter($output, static function (string $line) use ($file): bool {
                return '' !== trim($line) && 'No syntax errors detected in ' . $file !== $line;
            });
            $compiled++;

            if (0 !== $status || [] !== $extra) {
                $diagnostics[] = substr($file, strlen($root) + 1) . ': exit ' . $status . ', ' . implode(' ', $extra);
            }
        }
    }

    if ([] !== $diagnostics) {
        throw new RuntimeException(implode('; ', $diagnostics));
    }

    return $compiled . ' files in src/ and dependencies/ compile without diagnostics on PHP ' . PHP_VERSION;
});

$check('old core manifest', static function () use ($root): string {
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
    $command = escapeshellarg(PHP_BINARY) . ' -n -r ' . escapeshellarg($code) . ' ' . escapeshellarg($root);
    $output = [];
    exec($command . ' 2>&1', $output, $status);

    if (0 !== $status) {
        throw new RuntimeException(trim(implode(' ', $output)));
    }

    return 'a subclass that declares its own private $vite still loads';
});

$check('process ajax', static function () use ($root): string {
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
    $command = escapeshellarg(PHP_BINARY) . ' -n -r ' . escapeshellarg($code) . ' ' . escapeshellarg($root);
    $output = [];
    exec($command . ' 2>&1', $output, $status);

    if (0 !== $status || [] !== $output) {
        throw new RuntimeException('exit ' . $status . ', ' . trim(implode('; ', $output)));
    }

    return 'Tasks and Async log nothing on a request without an action or a nonce';
});

$check('no vendor files', static function () use ($repoRoot, $root): string {
    $vendors = array_unique([$repoRoot . '/vendor/', $root . '/vendor/']);
    $loaded = array_filter(get_included_files(), static function (string $file) use ($vendors): bool {
        foreach ($vendors as $vendor) {
            if (0 === strncmp($file, $vendor, strlen($vendor))) {
                return true;
            }
        }

        return false;
    });

    if ([] !== $loaded) {
        throw new RuntimeException('included ' . implode(', ', $loaded));
    }

    return count(get_included_files()) . ' files included, none under vendor/';
});

exit($failed ? 1 : 0);
