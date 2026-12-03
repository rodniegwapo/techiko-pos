---
name: running-tests
description: Use before running any test (php artisan test, phpunit, a --filter run) or any command that migrates, wipes or seeds a database. Tests run on their own database, techiko_pos_testing, so the app's data in techiko_pos is never wiped; this says how to run them and what never to run against techiko_pos.
---

# Running tests without wiping the app's data

The app's own database is **`techiko_pos`**: it holds the data the user works with in the browser. Tests use `RefreshDatabase`, which drops and rebuilds every table, so they run on a separate database, **`techiko_pos_testing`** (MySQL, same server, same user).

How this is enforced:
- `phpunit.xml` forces `DB_CONNECTION=mysql` and `DB_DATABASE=techiko_pos_testing` (`force="true"`, so `.env` can't override it).
- `tests/TestCase.php` refuses to start (exit 1) when the database isn't `*_testing` or `:memory:`, e.g. when the config is cached. If you see "Refusing to run tests on the database ...", run `php artisan config:clear`; never edit the guard or phpunit.xml to get past it.

## How to run tests

Laragon's `php` is 8.3 and the project needs 8.4+: use Herd's PHP, by its full path (the `php.bat` wrapper breaks `|` in `--filter`):

```bash
"/c/Users/P I S O N E T/.config/herd/bin/php85/php.exe" artisan test --filter=BalanceBreakdownTest
"/c/Users/P I S O N E T/.config/herd/bin/php85/php.exe" artisan test --filter="Wallet|ChannelBalances"
```

The **whole suite** runs out of PHP's default 128 MB, and `artisan test` doesn't pass `-d` flags to the PHPUnit process it starts, so run PHPUnit directly:

```bash
"/c/Users/P I S O N E T/.config/herd/bin/php85/php.exe" -d memory_limit=2G vendor/bin/phpunit --no-progress
```

`FinanceConnectionsTest` seeds 14 days of jollibee-corp money for real (once per class, about 2½ minutes) and makes the next class rebuild the database afterwards.

If `techiko_pos_testing` is missing (new machine), create it once; tests migrate it themselves:

```bash
"/c/laragon/bin/mysql/mysql-8.4.3-winx64/bin/mysql.exe" -uroot -e "CREATE DATABASE IF NOT EXISTS techiko_pos_testing"
```

## Never run tests on older code in this folder

`git stash`, `git checkout <commit>` or a branch switch can bring back a `phpunit.xml` and `tests/TestCase.php` without the test-database setting and the guard, and the next test then wipes `techiko_pos`. This happened on 2026-12-03. To compare with an older commit, use a separate worktree, and check its `phpunit.xml` forces `techiko_pos_testing` before running anything there.

## Never, without the user asking in so many words

Against `techiko_pos` (the default connection from `.env`):
- `php artisan migrate:fresh`, `migrate:refresh`, `migrate:reset`, `db:wipe`, `db:seed` of the full `DatabaseSeeder`
- tests or scripts with `DB_DATABASE=techiko_pos`, or a copy of phpunit.xml pointing there

A new feature's permissions go in with its own seeder (see the feature-permission-seeder skill), which the user runs on their data: `php artisan db:seed --class=<Feature>PermissionSeeder`. Plain `php artisan migrate` (new migrations only) is fine.

## Browser checks

`http://techiko-pos.test` runs on `techiko_pos`: data seen there is the user's, so make test records in tests, not by clicking through the app, unless the user asks.
