<?php

/**
 * Stand-ins for the WordPress functions the bundled Jetpack autoloader calls, so bin/smoke.php
 * can load through it without a database. Each follows WordPress 7.2 for the arguments the
 * autoloader passes. Options and transients live in memory and start empty, as on a Cold Start.
 * bin/smoke.php loads WordPress's own hook API (wp-includes/plugin.php) instead of standing in for it.
 *
 * @package ThemePlate
 */

/**
 * @param mixed $path
 */
function wp_normalize_path($path): string
{
    $path = (string) $path;
    $wrapper = '';

    if (wp_is_stream($path)) {
        [$wrapper, $path] = explode('://', $path, 2);
        $wrapper .= '://';
    }

    $path = (string) preg_replace('|(?<=.)/+|', '/', str_replace('\\', '/', $path));

    if (':' === substr($path, 1, 1)) {
        $path = ucfirst($path);
    }

    return $wrapper . $path;
}

function wp_is_stream(string $path): bool
{
    $separator = strpos($path, '://');

    return false !== $separator && in_array(substr($path, 0, $separator), stream_get_wrappers(), true);
}

function trailingslashit(string $value): string
{
    return untrailingslashit($value) . '/';
}

function untrailingslashit(string $value): string
{
    return rtrim($value, '/\\');
}

/**
 * @param mixed $value
 *
 * @return mixed
 */
function wp_unslash($value)
{
    if (is_array($value)) {
        return array_map('wp_unslash', $value);
    }

    return is_string($value) ? stripslashes($value) : $value;
}

function is_multisite(): bool
{
    return false;
}

/**
 * @param mixed $default_value
 *
 * @return mixed
 */
function get_option(string $option, $default_value = false)
{
    return $GLOBALS['cardanopress_smoke_options'][$option] ?? $default_value;
}

/**
 * @param mixed $default_value
 *
 * @return mixed
 */
function get_site_option(string $option, $default_value = false)
{
    return get_option($option, $default_value);
}

/**
 * @return mixed
 */
function get_transient(string $transient)
{
    return $GLOBALS['cardanopress_smoke_transients'][$transient] ?? false;
}

/**
 * @param mixed $value
 */
function set_transient(string $transient, $value, int $expiration = 0): bool
{
    $GLOBALS['cardanopress_smoke_transients'][$transient] = $value;

    return 0 <= $expiration;
}

function wp_trigger_error(string $function_name, string $message, int $error_level = E_USER_NOTICE): void
{
    trigger_error(('' === $function_name ? '' : $function_name . '(): ') . $message, $error_level);
}

function wp_debug_backtrace_summary(): string
{
    return '';
}
