# Postgres Cache for WordPress

A WordPress object cache drop-in that stores cached objects in PostgreSQL
through [pg4wp](https://github.com/PostgreSQL-For-Wordpress/postgresql-for-wordpress),
instead of Redis or another separate datastore.

This follows the idea from
[I replaced Redis with PostgreSQL and it's faster](https://dev.to/polliog/i-replaced-redis-with-postgresql-and-its-faster-4942):
keep the cache in the database WordPress already uses, use an `UNLOGGED` table
so writes skip the PostgreSQL write-ahead log, upsert with `ON CONFLICT`, expire
lazily on read and clean up on a schedule.

## Why

- **One datastore.** The shop already runs PostgreSQL through pg4wp. There is
  no Redis container, no Redis PHP extension, no second network hop and no
  second set of backups or credentials.
- **Fast writes.** `UNLOGGED` tables skip WAL writes. Cache rows may be lost on
  a crash, which is fine for a cache: WordPress rebuilds them.
- **Standard WordPress API.** `object-cache.php` implements the full
  `WP_Object_Cache` contract, so WordPress, WooCommerce and other plugins use it
  without knowing which backend is active.

## How it works

- `object-cache.php` is a small drop-in. It loads the plugin classes only when
  pg4wp is loaded (`PG4WP_ROOT`, `DB_DRIVER=pgsql`, `wpsqli_*`, `wpdb2`). If
  pg4wp is missing, WordPress keeps its default in-memory cache and the plugin
  shows an admin notice.
- All SQL goes through WordPress's `$wpdb` object, which pg4wp replaces with its
  PostgreSQL wrapper (`wpdb2`). The plugin never calls MySQL-only APIs.
- `includes/class-store.php` owns the SQL. The table is `wp_cache_entries` by
  default (`$wpdb->prefix` + `cache_entries`):

  | Column | Type | Notes |
  | --- | --- | --- |
  | `cache_key` | `varchar(255)` | primary key; contains prefix, group, blog id (multisite) and key |
  | `cache_group` | `varchar(191)` | group name, for group flush |
  | `cache_value` | `text` | PHP-serialized, base64-encoded value |
  | `expires_at` | `bigint` | Unix expiry timestamp; `0` means no expiry; indexed |
  | `created_at` | `bigint` | Unix write timestamp, used by the row cap |

- Writes use `REPLACE INTO` (translated by pg4wp to
  `INSERT ... ON CONFLICT (cache_key) DO UPDATE`), `INSERT IGNORE`
  (`ON CONFLICT DO NOTHING`) for `add`, and compare-and-swap `UPDATE` for
  `incr`/`decr`.
- Reads check the in-memory runtime cache first. On the persistent path an
  expired row or a corrupted value is deleted lazily and reported as a miss.
- Cleanup removes expired rows and trims the oldest rows above the soft row
  cap. It runs on a `wp_cron` event (`pgcache_cleanup`), on the write path when
  the cleanup interval has passed, and through WP-CLI.
- The table is created on activation and when the stored schema version differs
  from `PGCACHE_SCHEMA_VERSION`, never on every request.
- Every cache operation ignores database errors. A failed read is a miss and a
  failed write returns `false`; WordPress keeps working.

## Install

1. Install and activate [pg4wp](https://github.com/wilsonify/postgresql-for-wordpress)
   as the `wp-content/db.php` drop-in and `wp-content/pg4wp/` directory, with
   `DB_DRIVER` set to `pgsql`.
2. Copy this repository to `wp-content/plugins/postgres-cache-for-wordpress/`.
3. Activate **Postgres Cache for WordPress** in WordPress or with
   `wp plugin activate postgres-cache-for-wordpress/postgres-cache.php`.
   Activation creates the `UNLOGGED` table and installs
   `wp-content/object-cache.php`.
4. Check `wp pgcache stats`: `persistent: yes`, `unlogged: yes`.

The plugin has no Composer runtime dependencies. PHP 8.1 or newer is required.

## Settings

Constants or environment variables named `PGCACHE_*` win over WordPress filters
(`pgcache_<setting>`), then WordPress options (`pgcache_<setting>`), then the
defaults. All settings can be changed from the environment, so the same image
works on any environment.

| Setting | Env / constant | Option | Default | Meaning |
| --- | --- | --- | --- | --- |
| Enabled | `PGCACHE_ENABLED` | `pgcache_enabled` | `1` | `0` turns the cache off (every read is a miss, writes are no-ops) |
| Persistent | `PGCACHE_PERSISTENT` | `pgcache_persistent` | `1` | `0` keeps values in request memory only |
| Table | `PGCACHE_TABLE` | `pgcache_table` | `cache_entries` | table suffix; full name is `wp_cache_entries` |
| Prefix | `PGCACHE_PREFIX` | `pgcache_prefix` | empty | optional namespace prefix for keys, per site |
| Default TTL | `PGCACHE_DEFAULT_TTL` | `pgcache_default_ttl` | `3600` | seconds used when `set()` is called with `expire = 0`; `0` means no expiry |
| Max rows | `PGCACHE_MAX_ROWS` | `pgcache_max_rows` | `10000` | soft row cap; oldest rows are removed by cleanup |
| Cleanup interval | `PGCACHE_CLEANUP_INTERVAL` | `pgcache_cleanup_interval` | `300` | seconds between scheduled and write-path cleanups (minimum 30) |

Multisite keys always include the blog id for non-global groups. Global groups
and non-persistent groups follow the standard WordPress API
(`wp_cache_add_global_groups`, `wp_cache_add_non_persistent_groups`). WordPress
registers `counts`, `plugins` and `theme_json` as non-persistent, so they never
reach PostgreSQL.

## WP-CLI

```bash
wp pgcache stats      # hits, misses, hit rate, table, rows, unlogged, errors
wp pgcache flush      # delete every cached row and clear runtime memory
wp pgcache cleanup    # remove expired rows and enforce the max rows soft cap
```

## Supported object cache API

`wp_cache_init`, `wp_cache_get`, `wp_cache_set`, `wp_cache_add`,
`wp_cache_replace`, `wp_cache_delete`, `wp_cache_incr`, `wp_cache_decr`,
`wp_cache_flush`, `wp_cache_flush_runtime`, `wp_cache_flush_group`,
`wp_cache_get_multiple`, `wp_cache_set_multiple`, `wp_cache_add_multiple`,
`wp_cache_delete_multiple`, `wp_cache_add_global_groups`,
`wp_cache_add_non_persistent_groups`, `wp_cache_switch_to_blog`,
`wp_cache_reset`, `wp_cache_supports`, `wp_cache_close` and the
`WP_Object_Cache` class. `wp_cache_get_stats()` returns structured stats for
tooling. The global `$wp_object_cache` is set by `wp_cache_init`.

## Benchmark

The benchmark harness runs inside real WordPress with PostgreSQL and pg4wp:

```bash
wp --allow-root --path=/var/www/html eval-file /path/to/benchmark/benchmark.php
```

It measures `set`, `get` (hit), `get` (miss), `add`, `delete` and `incr` for
the PostgreSQL cache, an in-memory runtime-only cache (same behavior as the
WordPress default cache) and a disabled cache. Latency is microseconds per
operation from `hrtime()`; query counts come from `$wpdb->num_queries`.
See [docs/benchmark.md](docs/benchmark.md) for the recorded results and where
the cache is faster or slower.

## Tests

- Unit tests: `tests/run.sh` (PHPUnit, `tests/unit/`).
- Integration harness: `tests/integration/run.sh` starts throwaway PostgreSQL
  18 and WordPress 7.2 / WooCommerce 11.4.1 containers with pg4wp, installs the
  plugin and drop-in, and tests every cache operation, group and global flush,
  expiry, corrupted values, concurrency, multisite separation, activation,
  table creation, missing pg4wp, soft row cap, logs and a full WordPress +
  WooCommerce HTTP render with add to cart.

See [docs/testing.md](docs/testing.md).

## Limits and when Redis is still better

- **Single database.** The cache shares CPU, connections and storage with the
  database. On a busy site, cache traffic can compete with real queries and
  `UNLOGGED` tables are still written to disk during checkpoints.
- **No pub/sub or shared memory.** Every miss is a SQL round trip; Redis keeps
  hot data in RAM and avoids the database entirely. Object-heavy workloads that
  are mostly cache reads may be faster with Redis.
- **Not for multi-server shared cache without the database.** If several
  application servers share one Redis but do not share one database, Redis
  stays the simpler shared cache.
- **Crash safety.** `UNLOGGED` tables are truncated after a crash. That is fine
  for a cache, but do not store anything in the cache that cannot be rebuilt.
- **Row cap.** Use the soft row cap and cleanup interval to keep the table
  bounded. Large values make PostgreSQL rows larger and slower to read.

Use Redis when you need sub-millisecond reads, pub/sub, rate limiting shared
across separate databases, or very high write throughput beyond one database.

## Documentation

- [Changelog](docs/changelog.md)
- [Benchmark results](docs/benchmark.md)
- [Testing](docs/testing.md)

## License

MIT. See [LICENSE](LICENSE).
