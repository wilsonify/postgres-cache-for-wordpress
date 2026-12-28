# Testing

## Unit tests

The unit tests use PHPUnit and stubbed WordPress functions. They do not need a
database.

```bash
bash scripts/bootstrap.sh   # downloads tests/tools/phpunit.phar (ignored by git)
tests/run.sh
```

Or with Composer: `composer install && vendor/bin/phpunit --configuration phpunit.xml`.
`tests/run.sh` also runs the phar inside `php:8.4-cli` through Docker when PHP is
not installed locally.

Covered: configuration precedence and validation, store SQL and error handling,
cache API operations, runtime cache, non-persistent and global groups,
multisite key separation, object cloning, stats, invalid keys and wrappers.

## Integration harness

The integration harness runs against real WordPress 7.2, WooCommerce 11.4.1,
PostgreSQL 18 and pg4wp in throwaway Docker containers:

```bash
tests/integration/run.sh
```

Requirements: Docker and the shop WordPress image with WordPress 7.2,
WooCommerce 11.4.1 and pg4wp baked in. Set `WORDPRESS_IMAGE` and
`POSTGRES_IMAGE` to use another image. Defaults:

- `ghcr.io/wilsonify/renewed-renaissance-woocommerce:php8.4.29-wp7.2-wc11.4.1-20261228-pgcache`
- `postgres:18.4`

The harness verifies:

- PostgreSQL through pg4wp, WooCommerce active, drop-in loaded, plugin active;
- cache table exists and is `UNLOGGED`, with the expected columns and indexes;
- every cache operation and group/global/runtime flush;
- multiple operations, `incr`/`decr`, non-numeric reset;
- expiry and lazy deletion, corrupted values, orphaned expired rows;
- non-persistent groups and multisite key separation;
- parallel writers to the same key (8 processes × 200 increments and sets);
- soft row cap and write-path cleanup;
- schema upgrade only on version change;
- full WordPress + WooCommerce render over HTTP: home, shop, product, cart,
  checkout, my-account, login, admin pages, add-to-cart flow;
- empty WordPress debug log (no PHP notices, warnings or errors) and empty
  pg4wp error log;
- missing pg4wp fallback: the drop-in defines no cache functions when pg4wp is
  not loaded;

Latest local run: unit tests 31 tests, 133 assertions, 0 failures; integration
harness 81 scenario checks passed, concurrency 1600/1600 increments, 11/11 HTTP
render checks passed, WordPress debug log empty, pg4wp error log empty.

The harness needs the pg4wp change that loads `wp-includes/cache.php` only when
no `object-cache.php` drop-in exists. Without it pg4wp defines the core cache
class too early and WordPress never loads `object-cache.php`.

Set `KEEP_HARNESS=1` to keep the containers for debugging.
