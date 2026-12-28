# Changelog

All notable changes to Postgres Cache for WordPress are documented here.

## [1.0.0] - 2026-12-28

### Added

- WordPress object-cache drop-in backed by PostgreSQL through pg4wp
- `UNLOGGED` cache table `wp_cache_entries` with key, group, value, expiry and
  created timestamps, a primary key on `cache_key`, and indexes on expiry and
  group
- Full `WP_Object_Cache` API: get, set, add, replace, delete, incr, decr,
  flush, flush_runtime, flush_group, multiple operations, global groups,
  non-persistent groups, multisite blog switching, stats and feature support
  flags
- Upsert writes, lazy expiry on read, corrupted value cleanup, scheduled and
  write-path cleanup, and a soft row cap
- Settings through `PGCACHE_*` environment variables/constants, filters and
  WordPress options
- WP-CLI commands `wp pgcache flush|cleanup|stats|status`
- Activation table creation, schema version upgrades, drop-in install/remove,
  missing pg4wp admin notice and safe fallback
- Benchmark harness comparing PostgreSQL, in-memory and disabled caches
- PHPUnit unit tests and real WordPress 7.2 / WooCommerce 11.4.1 / PostgreSQL 18
  / pg4wp integration harness
