# Benchmark results

## How to reproduce

Run the harness inside real WordPress 7.2 with WooCommerce 11.4.1, PostgreSQL
18.4 and pg4wp, using the shop image:

```bash
wp --allow-root --path=/var/www/html eval-file /path/to/benchmark/benchmark.php
```

Optional environment variables:

- `PGCACHE_BENCH_ITERATIONS` (default `500`; the run below used `300`)
- `PGCACHE_BENCH_WARMUP` (default `20`)
- `PGCACHE_BENCH_JSON` (write machine-readable JSON to this file)

The harness compares three caches on the same WordPress request:

1. **postgres (persistent)** - the drop-in with `UNLOGGED` table storage.
2. **memory (runtime-only)** - `PGCACHE_PERSISTENT=0`, same behavior as the
   WordPress default in-memory object cache.
3. **disabled** - `PGCACHE_ENABLED=0`, every read is a miss and writes are no-ops.

Latency is microseconds per operation using `hrtime()`. `queries` comes from
`$wpdb->num_queries`. `get (runtime hit)` is the normal `wp_cache_get()` path,
which reads from the request's runtime memory first. `get (db hit)` uses
`force = true` to bypass runtime memory and measure the PostgreSQL read.

## Recorded results

Environment: WordPress 7.2, WooCommerce 11.4.1, PHP 8.4.29, PostgreSQL 18.4,
pg4wp with the shipped image, Docker on the same host as PostgreSQL. 300
iterations, 20 warmup iterations. One run; your host and networking will vary.

| Scenario | Operation | avg us | p50 us | p95 us | queries | q/op | hit rate |
| --- | --- | ---: | ---: | ---: | ---: | ---: | ---: |
| postgres (persistent) | set | 140.87 | 131.44 | 195.04 | 300 | 1.00 | 0.0% |
| postgres (persistent) | get (runtime hit) | 0.38 | 0.38 | 0.43 | 0 | 0.00 | 100.0% |
| postgres (persistent) | get (db hit) | 241.28 | 236.42 | 269.87 | 300 | 1.00 | 100.0% |
| postgres (persistent) | get (miss) | 234.28 | 229.63 | 270.41 | 300 | 1.00 | 0.0% |
| postgres (persistent) | add | 309.15 | 316.62 | 420.19 | 560 | 1.87 | 0.0% |
| postgres (persistent) | delete | 64.21 | 62.33 | 67.68 | 300 | 1.00 | 0.0% |
| postgres (persistent) | incr | 333.54 | 321.31 | 416.66 | 600 | 2.00 | 0.0% |
| memory (runtime-only) | set | 0.46 | 0.40 | 0.56 | 0 | 0.00 | 0.0% |
| memory (runtime-only) | get (runtime hit) | 0.36 | 0.36 | 0.40 | 0 | 0.00 | 100.0% |
| memory (runtime-only) | get (db hit) | 0.32 | 0.31 | 0.34 | 0 | 0.00 | 0.0% |
| memory (runtime-only) | get (miss) | 0.35 | 0.35 | 0.38 | 0 | 0.00 | 0.0% |
| memory (runtime-only) | add | 0.42 | 0.41 | 0.49 | 0 | 0.00 | 0.0% |
| memory (runtime-only) | delete | 0.36 | 0.36 | 0.40 | 0 | 0.00 | 0.0% |
| memory (runtime-only) | incr | 0.40 | 0.40 | 0.44 | 0 | 0.00 | 0.0% |
| disabled | set | 0.08 | 0.08 | 0.10 | 0 | 0.00 | 0.0% |
| disabled | get (runtime hit) | 0.06 | 0.06 | 0.08 | 0 | 0.00 | 0.0% |
| disabled | get (db hit) | 0.06 | 0.06 | 0.08 | 0 | 0.00 | 0.0% |
| disabled | get (miss) | 0.06 | 0.06 | 0.07 | 0 | 0.00 | 0.0% |
| disabled | add | 0.11 | 0.07 | 0.09 | 0 | 0.00 | 0.0% |
| disabled | delete | 0.06 | 0.06 | 0.07 | 0 | 0.00 | 0.0% |
| disabled | incr | 0.07 | 0.07 | 0.08 | 0 | 0.00 | 0.0% |

## Where it is faster or slower

- **Runtime hits are as fast as the default cache.** About 0.38 us per get
  with zero queries. Repeated reads in one request never touch PostgreSQL.
- **A persistent read costs one query.** About 0.24 ms per forced database
  read on the benchmark host, including pg4wp SQL translation. This is the
  price of one datastore instead of a separate in-memory server.
- **Writes are one query for `set` and `delete`, two for `add` and
  `incr`/`decr`.** `add` first checks for an existing live row so it can
  return `false` without overwriting. `incr`/`decr` use an optimistic
  compare-and-swap loop (`fetch`, then `UPDATE ... WHERE cache_value = old`),
  so two queries when there is no contention. Under contention the loop may
  retry; a test with 8 parallel writers × 200 increments lost zero updates.
- **The disabled cache is fastest in this micro-benchmark** because it does no
  work at all: every get misses and every write is a no-op. It is not faster
  for a real page, because WordPress then rebuilds options, posts and metadata
  from normal SQL queries on every request. Page render timing is a better
  measure of "cache on vs cache off"; see stage proof in the deployment report.
- **Compared with Redis in this shop**: Redis had been removed from the image
  and cluster before this change, so there is no head-to-head Redis number to
  report here. A local Unix/TCP Redis get is normally tens of microseconds;
  PostgreSQL plus pg4wp is about 0.24 ms per persistent read, slower per
  micro-operation but with no second container, extension, network hop,
  credential set or backup path. Runtime hits stay in PHP memory, so most
  reads in a request do not pay either cost.
