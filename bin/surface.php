<?php // phpcs:ignore PSR1.Files.SideEffects.FoundWithSymbols

/**
 * Prints the public API of the 2.x classes under <root>/src as JSON, through Reflection.
 *
 * Usage: php bin/surface.php <root>
 *
 * 2.x classes are every class file under src/ outside src/Chain/. For each: kind, final, abstract,
 * parent, interfaces, traits, constants (visibility, final, value), public and protected
 * properties (static, readonly, type, default) and methods (static, abstract, final, declaring
 * class, return type, parameters with type, default, by-reference, variadic). bin/frozen.php
 * compares the output for the base tag with the output for the working tree.
 *
 * @package ThemePlate
 */

$root = realpath($argv[1] ?? '');

if (false === $root || ! is_dir($root . '/src')) {
    fwrite(STDERR, 'usage: php bin/surface.php <root with src/>' . PHP_EOL);
    exit(1);
}

// Values wp-includes/default-constants.php defines; HttpHelper::HTTP_TIMEOUT_SECONDS reads one.
define('MINUTE_IN_SECONDS', 60);
define('HOUR_IN_SECONDS', 60 * MINUTE_IN_SECONDS);
define('DAY_IN_SECONDS', 24 * HOUR_IN_SECONDS);
define('WEEK_IN_SECONDS', 7 * DAY_IN_SECONDS);
define('MONTH_IN_SECONDS', 30 * DAY_IN_SECONDS);
define('YEAR_IN_SECONDS', 365 * DAY_IN_SECONDS);

spl_autoload_register(static function (string $class) use ($root): void {
    $prefixes = [
        'CardanoPress\\Dependencies\\' => $root . '/dependencies/',
        'CardanoPress\\' => $root . '/src/',
    ];

    foreach ($prefixes as $prefix => $directory) {
        if (0 === strncmp($class, $prefix, strlen($prefix))) {
            $file = $directory . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

            if (is_file($file)) {
                require $file;
            }

            return;
        }
    }
});

$type = static function (?ReflectionType $type): ?string {
    return null === $type ? null : (string) $type;
};

$visibility = static function (Reflector $member): string {
    /** @var ReflectionClassConstant|ReflectionMethod|ReflectionProperty $member */
    if ($member->isPublic()) {
        return 'public';
    }

    return $member->isProtected() ? 'protected' : 'private';
};

$classes = [];
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src', FilesystemIterator::SKIP_DOTS));

foreach ($files as $file) {
    $relative = substr((string) $file, strlen($root . '/src/'));

    if ('php' !== pathinfo($relative, PATHINFO_EXTENSION) || 'index.php' === basename($relative)) {
        continue;
    }

    if (0 === strncmp($relative, 'Chain/', 6)) {
        continue;
    }

    $classes[] = 'CardanoPress\\' . str_replace('/', '\\', substr($relative, 0, -4));
}

sort($classes);
$surface = [];

foreach ($classes as $name) {
    if (! class_exists($name) && ! interface_exists($name) && ! trait_exists($name)) {
        throw new RuntimeException($name . ' did not load');
    }

    $class = new ReflectionClass($name);
    $parent = $class->getParentClass();
    $entry = [
        'kind' => $class->isInterface() ? 'interface' : ($class->isTrait() ? 'trait' : 'class'),
        'final' => $class->isFinal(),
        'abstract' => $class->isAbstract(),
        'parent' => false === $parent ? null : $parent->getName(),
        'interfaces' => $class->getInterfaceNames(),
        'traits' => $class->getTraitNames(),
        'constants' => [],
        'properties' => [],
        'methods' => [],
    ];

    sort($entry['interfaces']);
    sort($entry['traits']);

    foreach ($class->getReflectionConstants() as $constant) {
        $entry['constants'][$constant->getName()] = [
            'visibility' => $visibility($constant),
            'final' => $constant->isFinal(),
            'class' => $constant->getDeclaringClass()->getName(),
            'value' => $constant->getValue(),
        ];
    }

    $defaults = $class->getDefaultProperties();

    foreach ($class->getProperties() as $property) {
        if ($property->isPrivate()) {
            continue;
        }

        $entry['properties'][$property->getName()] = [
            'visibility' => $visibility($property),
            'static' => $property->isStatic(),
            'readonly' => $property->isReadOnly(),
            'class' => $property->getDeclaringClass()->getName(),
            'type' => $type($property->getType()),
            'default' => $property->hasDefaultValue() ? ($defaults[$property->getName()] ?? null) : '(none)',
        ];
    }

    foreach ($class->getMethods() as $method) {
        if ($method->isPrivate()) {
            continue;
        }

        $parameters = [];

        foreach ($method->getParameters() as $parameter) {
            $default = '(none)';

            if ($parameter->isDefaultValueAvailable()) {
                $default = $parameter->isDefaultValueConstant()
                    ? 'constant ' . $parameter->getDefaultValueConstantName()
                    : $parameter->getDefaultValue();
            }

            $parameters[] = [
                'name' => $parameter->getName(),
                'type' => $type($parameter->getType()),
                'optional' => $parameter->isOptional(),
                'default' => $default,
                'byReference' => $parameter->isPassedByReference(),
                'variadic' => $parameter->isVariadic(),
                'promoted' => $parameter->isPromoted(),
            ];
        }

        $entry['methods'][$method->getName()] = [
            'visibility' => $visibility($method),
            'static' => $method->isStatic(),
            'abstract' => $method->isAbstract(),
            'final' => $method->isFinal(),
            'class' => $method->getDeclaringClass()->getName(),
            'returnsReference' => $method->returnsReference(),
            'return' => $type($method->getReturnType()),
            'parameters' => $parameters,
        ];
    }

    ksort($entry['constants']);
    ksort($entry['properties']);
    ksort($entry['methods']);
    $surface[$name] = $entry;
}

echo json_encode($surface, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), PHP_EOL;
