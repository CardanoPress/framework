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

Arguments after `--` go to `themeplate setup`. Lint and analyse do not need a database, so `composer run setup -- --db-creation=false` is enough for them.

Setup keeps an existing `.cache/` as it is, even when it holds another WordPress version. Delete `.cache/` before running setup on a machine that ran it before, or after the pin changes.

### Lint and analyse

```sh
composer run lint
composer run analyse
```

Use `composer install`, never `composer update`, for day-to-day work, so the locked tools stay in place.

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
