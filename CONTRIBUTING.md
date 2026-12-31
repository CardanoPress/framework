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

The development tools need PHP 8.2 or later, the version `composer.json` requires. Only the smoke check runs on PHP 7.4 (see Smoke-check the shipped bundle).

Setup keeps an existing `.cache/` as it is, even when it holds another WordPress version. Delete `.cache/` before running setup on a machine that ran it before, or after the pin changes.

### Lint and analyse

```sh
composer run lint
composer run analyse
```

Use `composer install`, never `composer update`, for day-to-day work, so the locked tools stay in place.

### Keep the 2.x files as they are

Every 3.x release ships the files of v2.19.6 byte for byte, apart from the named exceptions below, and adds new code only under `src/Chain/`, until the release that removes the 2.x Blockfrost client. A site can run an older plugin on PHP 7.4 next to a plugin that bundles 3.x, and the Jetpack autoloader then loads the newest copy of each class from any plugin. Kept as they are, the 2.x classes still run on PHP 7.4 and never load a file from `src/Chain/`, which needs PHP 8.2. Write new code in `src/Chain/`, and never reference it from the 2.x files.

```sh
composer run frozen
composer run compat
```

`composer run frozen` compares the files a release archive ships (tracked, without `export-ignore`) with the `v2.19.6` tag, which must be fetched (`git fetch origin tag v2.19.6`); pass another tag after `--` to compare with it. It fails on a removed or changed file, on a new file outside `src/Chain/`, and on a `composer.json` change outside `require.php` and the keys Composer reads only for the root package (`config`, `scripts`, `require-dev`, `autoload-dev`, `minimum-stability`, `prefer-stable`). It also compares the public API of the 2.x classes through Reflection (`bin/surface.php`).

A 2.x file changes only as a named exception: `EXCEPTED_FILES` in `bin/frozen.php` lists its path with the Git blob it must have (`git hash-object <path>`), so any later edit to it fails again until the list is updated. Such a change must still parse on PHP 7.4, keep the public API, and stay free of references to `src/Chain/`. The list holds three files:

- `src/Foundation/AbstractLicenser.php`: `getErrorMessage()` casts an expired license's date to a string before `strtotime()`, so a `null` date raises no deprecation and gives the same message as on PHP 7.4.
- `src/Helpers/WalletHelper.php`: `getCardanoscanLink()` sends a wallet's testnet side to the explorer of the site's Testnet Network, read from the `cardanopress_testnet_network` filter (`preview`, otherwise `preprod`), instead of Cardanoscan's retired testnet explorer.
- `src/Traits/HasLicense.php`: `licenseKeyConfig()` casts the saved license status to a string before `json_decode()`, so a `null` status raises no deprecation and gives the same result as on PHP 7.4.

`composer run compat` runs PHPCompatibilityWP for PHP 7.4 and later over `dependencies/` and fails on any error, and on any warning other than the six that v2.19.6 already had (`bin/compat.php` lists them). PHPCompatibility 9.3.5 does not know PHP 8 syntax, so the PHP 7.4 parse in the smoke check is the gate for that.

A refresh of the shipped bundle in `dependencies/` starts on the 2.19.x line. Release it there first, then copy that tag's `dependencies/` to `main` and name the new tag as the base in `bin/frozen.php`, `bin/compat.php`, `.github/workflows/checks.yml` and this file.

### Continuous integration

The `Checks` workflow (`.github/workflows/checks.yml`) runs on every pull request to `main`, on every push to `main`, and on demand. It has one job per PHP version. Each job runs `composer install` from the lock and `composer run setup -- --db-creation=false`, then:

- `composer run lint`, `composer run analyse`, `composer run compat` and `composer run frozen` on PHP 8.2 and 8.6 only. Their results come from configuration, not from the PHP that runs them: PHPStan analyses for the `config.platform.php` version in `composer.json`, and PHPCompatibility checks the `testVersion` in `phpcs.xml`. The newest PHP is there to catch the tools themselves breaking on a new release. These jobs fetch the `v2.19.6` tag for `composer run frozen`.
- `composer run consumer`, then `php bin/smoke.php` on PHP 7.4, 8.2, 8.3, 8.4, 8.5 and 8.6 (see Smoke-check the shipped bundle). The PHP 7.4 job installs the tools and builds the consumer package on PHP 8.2, switches to PHP 7.4, and checks that it now runs 7.4 before the smoke.

The jobs set PHP up with `shivammathur/setup-php`, which uses the development `php.ini` with `memory_limit=-1` and the latest Composer 2 release.

To read a result, open the pull request's checks, or the run under the repository's Actions tab. Each job is listed as `Checks / PHP <version>`, and each step is labelled `Run <command>`, so a failed step is the command to rerun locally on that PHP version. The last step, `Run the smoke on PHP <version>`, prints the PHP version, checks it, and runs `php bin/smoke.php`. From a terminal:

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

Lint, analyse and every other local run load the development `vendor/autoload.php`. Its Composer `files` autoloads (the PHP 8.0 polyfill, `trigger_deprecation()`) hide gaps in the shipped bundle, because Mozart drops those autoloads from `dependencies/`. `bin/smoke.php` loads the shipped files the way a site does instead: through the manifests of the Jetpack autoloader that every CardanoPress plugin bundles.

`composer run consumer` builds that site-side copy in `.cache/consumer/`: it copies the files a release archive ships (tracked files without `export-ignore`, as they are in the working tree, so stage a new file first), installs them next to the Jetpack autoloader with an authoritative classmap, and needs network access for that install. The smoke then loads only `.cache/consumer/vendor/autoload_packages.php`, with WordPress's hook API from the `composer run setup` copy and a few WordPress functions from `bin/smoke-wordpress.php`. It needs no database, network or `vendor/`.

It sends a mocked Blockfrost request through a retry, calls the bundle directly, checks the bundle's Composer `files` autoloads and the global functions it calls, parses every 2.x and bundle file, compiles every PHP file in `src/` and `dependencies/` with full error reporting, checks that a `Manifest` from an older CardanoPress still extends `AbstractManifest`, sends the bundled task runner an AJAX request without an action or a nonce, runs the 2.x Blockfrost path the way core and the extensions call it, and checks the Cardanoscan links of each wallet network against the `cardanopress_testnet_network` filter. On PHP 8.2 and later it also checks `CardanoPress\Chain\ChainClient` for each provider and Network.

Before each release, run it on the release head under PHP 7.4, 8.2, 8.3, 8.4, 8.5 and 8.6: every released minor version that `composer.json` allows, and PHP 7.4, on which sites with an older plugin still load the 2.x classes from this release. The `Checks` workflow does this on every push to `main` (see Continuous integration), so when the release head is the tip of `main`, its passing run covers it:

```sh
composer run consumer
php bin/smoke.php
```

Build the consumer once with the development tools (PHP 8.2 or later), then run `php bin/smoke.php` once with each PHP version. `composer run smoke` runs the same script on the PHP that Composer runs on. Rebuild the consumer after any change to the shipped files: the `consumer copy current` check fails until you do. To check another tree that holds `src/` and `dependencies/`, such as a worktree of a release tag, build its consumer with `php bin/consumer.php <package-root>` and the two Composer commands of the `consumer` script with `-d <package-root>/.cache/consumer`, then pass its path: `php bin/smoke.php <package-root>`. The tree must keep `dependencies/composer.lock`, which release archives leave out.

Each check prints one `PASS`, `FAIL` or `SKIP` line. `SKIP` marks a check that does not apply to the running PHP: `chain clients` below PHP 8.2. The script exits non-zero if any check fails, if PHP reports a warning, notice or deprecation, or if it dies before its last check (a fatal or parse error prints `FAIL fatal`). Release only when every run passes. Run it again after every refresh of `dependencies/`.

When a check fails:

- `jetpack manifest` or `consumer copy current`: run `composer run setup` or `composer run consumer` again.
- `php 7.4 syntax`: a 2.x or bundle file uses syntax PHP 7.4 cannot parse. Only the run on PHP 7.4 checks this. Move the code to `src/Chain/`.
- `2.x callers` or `included files`: a 2.x call path reached a class that did not load, or loaded a file from `src/Chain/`, or from outside the consumer package. Keep 2.x files free of references to `src/Chain/`.
- `cardanoscan links`: `WalletHelper::getCardanoscanLink()` gave a wrong explorer link. A testnet wallet must reach `preview.cardanoscan.io` when the filter answers `preview` and `preprod.cardanoscan.io` otherwise, and other networks keep their own explorer.
- `files autoload <package>`: a bundled package's Composer `files` autoload is not loaded. Load it from `dependencies/compatibility.php`. If nothing the framework reaches needs that file, add the package to `$filesExempt` in `bin/smoke.php` with the reason.
- `undefined functions`: the bundle calls a global function that neither PHP, the bundle nor WordPress defines. Fix the bundle. If the call sits behind an extension or `function_exists()` check, add the name to `$callsExempt` with the reason.
- `compile`: a shipped file prints a diagnostic when PHP compiles it, such as a deprecation on a new PHP release. Sites see it whenever they compile every file, for example with opcache preloading. `php -l` exits 0 on a deprecation, so the check fails on any output besides the success line. Below PHP 8.2 it skips `src/Chain/`, which needs PHP 8.2. Fix the file, or drop it from the bundle in the `action-prefix` script of `dependencies/composer.json` when nothing loads it.
- `old core manifest`: a subclass shaped like the `Manifest` of CardanoPress 1.12.0 to 1.28.0, which declares its own `private Vite $vite`, no longer loads. A site runs the newest framework copy among its active plugins, so one current extension's copy runs under these older cores, which then fatal on every request. Keep `AbstractManifest::$vite` private, and add no property to `AbstractManifest` that a released core `Manifest` declares with a narrower visibility.
- `process ajax`: the bundled ThemePlate Process raises a PHP diagnostic on an `admin-ajax.php` request without an `action`, or on a request for its own action without a `nonce`; or, on the first, `Tasks` no longer hooks its runner on `init` and `shutdown`; or, on the second, `Async` runs its callback. Bots send such requests, and on PHP 8 sites log the warning even with `WP_DEBUG` off. Fix it in Process upstream, then update the bundle: Process 2.9.1 checks both fields with `isset()` before reading them.

The `action-prefix` script deletes `GuzzleHttp/Promise/Is.php` from the bundle. PHP 8.6 deprecates `is` as a class name. `guzzlehttp/promises` 2.6 deprecates the class in favour of `State` and no longer calls it, but still ships it. Upstream removes it only in promises 4.0, which requires PHP 8, so no update fixes it while the bundle must still run on PHP 7.4 (see Keep the 2.x files as they are). Remove the step once the bundle uses promises 4.0. The step uses `rm` without `-f` so the build fails once the file is gone, as a reminder.
