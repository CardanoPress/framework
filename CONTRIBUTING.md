# Contributing

## Development

Lint and static analysis must give the same result on every machine, so both the development tools and the WordPress copy they scan are pinned:

- `composer.lock` locks the development tools (PHPStan, PHP_CodeSniffer, the WordPress stubs and their extensions). It covers development only; the shipped bundle in `dependencies/` has its own lock.
- `composer run setup` installs a fixed WordPress release into `.cache/`, which `phpstan.neon` scans. The release matches the minor version of the locked `php-stubs/wordpress-stubs`.

### Set up

```sh
composer install
composer run setup -- --db-host=<host> --db-name=<name> --db-user=<user> --db-pass=<pass>
```

Arguments after `--` go to `themeplate setup`. Lint, analyse and the release smoke check do not need a database, so `composer run setup -- --db-creation=false` is enough for them.

Setup keeps an existing `.cache/` as it is, even when it holds another WordPress version. Delete `.cache/` before running setup on a machine that ran it before, or after the pin changes.

### Lint and analyse

```sh
composer run lint
composer run analyse
```

Use `composer install`, never `composer update`, for day-to-day work, so the locked tools stay in place.

### Continuous integration

The `Checks` workflow (`.github/workflows/checks.yml`) runs on every pull request to `main` or `2.19.x`, on every push to either, and on demand. It has one job per PHP version. Each job runs `composer install` from the lock and `composer run setup -- --db-creation=false`, then:

- `composer run lint` and `composer run analyse` on PHP 7.4 and 8.6 only. Their results come from configuration, not from the PHP that runs them: PHPStan analyses for the `config.platform.php` version in `composer.json`, and PHPCompatibility checks the `testVersion` in `phpcs.xml`. The newest PHP is there to catch the tools themselves breaking on a new release.
- `php bin/smoke.php` on PHP 7.4, 8.2, 8.3, 8.4, 8.5 and 8.6, every released minor version that `composer.json` allows (see Smoke-check the shipped bundle).

The jobs set PHP up with `shivammathur/setup-php`, which uses the development `php.ini` with `memory_limit=-1` and the latest Composer 2 release.

To read a result, open the pull request's checks, or the run under the repository's Actions tab. Each job is listed as `Checks / PHP <version>`, and each step is labelled `Run <command>`, so a failed step is the command to rerun locally on that PHP version. From a terminal:

```sh
gh run list --workflow checks.yml --branch <branch>
gh run view <run-id> --log-failed
```

To rerun, use Re-run jobs on the run page, or `gh run rerun <run-id> --failed`. To run the workflow on a branch without a pull request, use Run workflow on the workflow's Actions page, or `gh workflow run checks.yml --ref <branch>`.

### Refresh the tools and the WordPress pin

Refresh both in the same change:

1. Run `composer update`.
2. Read the locked stubs version with `composer show php-stubs/wordpress-stubs`.
3. In the `setup` script in `composer.json`, set `--wp-version` to the latest WordPress `X.Y.Z` release of the same `X.Y` minor.
4. Delete `.cache/`, then run `composer run setup -- --db-creation=false`. Check that `.cache/wordpress/wp-includes/version.php` reports the pinned version: setup matches it as a prefix against the releases wordpress.org currently offers, so a pin such as `6.9.1` could install `6.9.12`.
5. Run `composer run lint` and `composer run analyse`.
6. Commit `composer.json` and `composer.lock` together.

`composer update` needs the advisory waiver in `composer.json` (`config.audit.ignore`). `coenjacobs/mozart` 0.7.1 requires `league/flysystem` 1.x, and Composer blocks every 1.x release for advisory `PKSA-w9tt-7782-78jx`, which has no fixed 1.x release. Mozart is a development-only build tool and flysystem is never shipped. The waiver is limited to that one advisory, and to blocking only (`"apply": "block"`): security blocking stays on for every other advisory, and `composer audit` still reports this one. Installing from the lock does not need the waiver.

Keep the waiver in the `audit.ignore` form, and add no `policy.advisories` key. Once that key is set, Composer ignores the `audit` advisory settings. Composer 2.11 and later also include the `policy` block in the lock's content hash while 2.10 does not, so a lock written on one would show as out of date on the other. Remove the waiver once mozart no longer needs flysystem 1.x.

## Release

### Smoke-check the shipped bundle

Lint, analyse and every other local run load the development `vendor/autoload.php`. Its Composer `files` autoloads (the PHP 8.0 polyfill, `trigger_deprecation()`) hide gaps in the shipped bundle, because Mozart drops those autoloads from `dependencies/`. `bin/smoke.php` loads only `src/` and `dependencies/`, the way a site does. It sends a mocked Blockfrost request through a retry, calls the bundle directly, checks the bundle's Composer `files` autoloads and the global functions it calls, compiles every PHP file in `src/` and `dependencies/` with full error reporting, checks that a `Manifest` from an older CardanoPress still extends `AbstractManifest`, and sends the bundled task runner an AJAX request without an action or a nonce. It needs the WordPress copy from `composer run setup` (see Set up), but no database, network or `vendor/`.

Before each release, run it on the release head under every PHP version `composer.json` allows: 7.4, 8.2, 8.3, 8.4, 8.5 and 8.6. The `Checks` workflow does this on every push to `main` or `2.19.x` (see Continuous integration), so when the release head is the tip of its branch, its passing run covers it:

```sh
php bin/smoke.php
composer run smoke
```

`php bin/smoke.php` runs it on whichever PHP `php` is, so run it once with each PHP version. `composer run smoke` runs the same script on the PHP that Composer runs on. To check another tree that holds `src/` and `dependencies/`, such as a worktree of a release tag, pass its path: `php bin/smoke.php <package-root>`. The tree must keep `dependencies/composer.lock`, which release archives leave out.

Each check prints one `PASS` or `FAIL` line, and the script exits non-zero if any check fails. Release only when every run passes. Run it again after every refresh of `dependencies/`.

When a check fails:

- `files autoload <package>`: a bundled package's Composer `files` autoload is not loaded. Load it from `dependencies/compatibility.php`. If nothing the framework reaches needs that file, add the package to `$filesExempt` in `bin/smoke.php` with the reason.
- `undefined functions`: the bundle calls a global function that neither PHP, the bundle nor WordPress defines. Fix the bundle. If the call sits behind an extension or `function_exists()` check, add the name to `$callsExempt` with the reason.
- `compile`: a shipped file prints a diagnostic when PHP compiles it, such as a deprecation on a new PHP release. Sites see it whenever they compile every file, for example with opcache preloading. `php -l` exits 0 on a deprecation, so the check fails on any output besides the success line. Fix the file, or drop it from the bundle in the `action-prefix` script of `dependencies/composer.json` when nothing loads it.
- `old core manifest`: a subclass shaped like the `Manifest` of CardanoPress 1.12.0 to 1.28.0, which declares its own `private Vite $vite`, no longer loads. A site runs the newest framework copy among its active plugins, so one current extension's copy runs under these older cores, which then fatal on every request. Keep `AbstractManifest::$vite` private, and add no property to `AbstractManifest` that a released core `Manifest` declares with a narrower visibility.
- `process ajax`: the bundled ThemePlate Process raises a PHP diagnostic on an `admin-ajax.php` request without an `action`, or on a request for its own action without a `nonce`; or, on the first, `Tasks` no longer hooks its runner on `init` and `shutdown`; or, on the second, `Async` runs its callback. Bots send such requests, and on PHP 8 sites log the warning even with `WP_DEBUG` off. Fix it in Process upstream, then update the bundle: Process 2.9.1 checks both fields with `isset()` before reading them.

The `action-prefix` script deletes `GuzzleHttp/Promise/Is.php` from the bundle. PHP 8.6 deprecates `is` as a class name. `guzzlehttp/promises` 2.6 deprecates the class in favour of `State` and no longer calls it, but still ships it. Upstream removes it only in promises 4.0, which requires PHP 8, so no update fixes it while the framework supports PHP 7.4. Remove the step once the bundle uses promises 4.0. The step uses `rm` without `-f` so the build fails once the file is gone, as a reminder.
