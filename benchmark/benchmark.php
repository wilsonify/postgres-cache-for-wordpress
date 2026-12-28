<?php
/**
 * Benchmark harness for Postgres Cache for WordPress.
 *
 * Run inside a real WordPress (with pg4wp and PostgreSQL) through WP-CLI:
 *
 *   wp --allow-root --path=/var/www/html eval-file /path/to/benchmark.php
 *
 * Optional environment:
 *   PGCACHE_BENCH_ITERATIONS (default 500)
 *   PGCACHE_BENCH_WARMUP     (default 20)
 *
 * It measures the Postgres object cache, an in-memory runtime-only cache
 * (the same behaviour as WordPress's default cache) and a disabled cache.
 * Latency is microseconds per operation; queries come from $wpdb->num_queries.
 */

if ( ! defined( 'ABSPATH' ) ) {
    fwrite( STDERR, "Run this file through wp eval-file inside WordPress.\n" );
    exit( 1 );
}

$iterations = (int) getenv( 'PGCACHE_BENCH_ITERATIONS' );
if ( $iterations <= 0 ) {
    $iterations = 500;
}
$warmup = (int) getenv( 'PGCACHE_BENCH_WARMUP' );
if ( $warmup < 0 ) {
    $warmup = 20;
}

function pgcache_bench_percentile( $values, $percentile ) {
    sort( $values );
    $index = (int) floor( ( count( $values ) - 1 ) * $percentile );
    return $values[ $index ];
}

/**
 * Run one scenario with a given WP_Object_Cache instance.
 */
function pgcache_bench_run( $label, $cache, $iterations, $warmup ) {
    global $wpdb;
    $GLOBALS['wp_object_cache'] = $cache;

    $group = 'pgcache_bench';
    $results = array();

    $measure = function ( $name, $callback ) use ( $iterations, $warmup ) {
        global $wpdb;
        for ( $i = 0; $i < $warmup; $i++ ) {
            $callback( $i, true );
        }
        $times = array();
        $queries_before = (int) $wpdb->num_queries;
        $hits_before = isset( $GLOBALS['wp_object_cache']->cache_hits ) ? (int) $GLOBALS['wp_object_cache']->cache_hits : 0;
        $misses_before = isset( $GLOBALS['wp_object_cache']->cache_misses ) ? (int) $GLOBALS['wp_object_cache']->cache_misses : 0;
        for ( $i = 0; $i < $iterations; $i++ ) {
            $start = hrtime( true );
            $callback( $i, false );
            $times[] = ( hrtime( true ) - $start ) / 1000.0;
        }
        $queries = (int) $wpdb->num_queries - $queries_before;
        $hits = ( isset( $GLOBALS['wp_object_cache']->cache_hits ) ? (int) $GLOBALS['wp_object_cache']->cache_hits : 0 ) - $hits_before;
        $misses = ( isset( $GLOBALS['wp_object_cache']->cache_misses ) ? (int) $GLOBALS['wp_object_cache']->cache_misses : 0 ) - $misses_before;
        $total = $hits + $misses;
        return array(
            'op'         => $name,
            'avg_us'     => array_sum( $times ) / count( $times ),
            'p50_us'     => pgcache_bench_percentile( $times, 0.50 ),
            'p95_us'     => pgcache_bench_percentile( $times, 0.95 ),
            'queries'    => $queries,
            'queries_op' => $queries / max( 1, $iterations ),
            'hits'       => $hits,
            'misses'     => $misses,
            'hit_rate'   => $total > 0 ? $hits / $total : 0.0,
        );
    };

    $prefix = 'k' . getmypid() . '_' . wp_generate_password( 6, false );

    // Populate values for read tests.
    for ( $i = 0; $i < $iterations; $i++ ) {
        $cache->set( $prefix . '_get_' . $i, array( 'id' => $i, 'data' => str_repeat( 'x', 200 ) ), $group, 300 );
    }

    $results[] = $measure( 'set', function ( $i, $is_warmup ) use ( $cache, $prefix, $group ) {
        $cache->set( $prefix . '_set_' . $i, array( 'id' => $i, 'data' => str_repeat( 'x', 200 ) ), $group, 300 );
    } );
    $results[] = $measure( 'get (runtime hit)', function ( $i, $is_warmup ) use ( $cache, $prefix, $group ) {
        $cache->get( $prefix . '_get_' . $i % 500, $group );
    } );
    $results[] = $measure( 'get (db hit)', function ( $i, $is_warmup ) use ( $cache, $prefix, $group ) {
        $cache->get( $prefix . '_get_' . $i % 500, $group, true );
    } );
    $results[] = $measure( 'get (miss)', function ( $i, $is_warmup ) use ( $cache, $prefix, $group ) {
        $cache->get( $prefix . '_missing_' . $i, $group );
    } );
    $results[] = $measure( 'add', function ( $i, $is_warmup ) use ( $cache, $prefix, $group ) {
        $cache->add( $prefix . '_add_' . $i, 'value-' . $i, $group, 300 );
    } );
    $results[] = $measure( 'delete', function ( $i, $is_warmup ) use ( $cache, $prefix, $group ) {
        $cache->delete( $prefix . '_set_' . $i, $group );
    } );
    for ( $i = 0; $i < $iterations; $i++ ) {
        $cache->set( $prefix . '_incr_' . $i, 0, $group, 300 );
    }
    $results[] = $measure( 'incr', function ( $i, $is_warmup ) use ( $cache, $prefix, $group ) {
        $cache->incr( $prefix . '_incr_' . $i, 1, $group );
    } );

    $stats = method_exists( $cache, 'get_stats' ) ? $cache->get_stats() : array();
    $cache->flush_group( $group );
    $cache->flush_group( 'pgcache_bench' );

    return array(
        'scenario' => $label,
        'ops'      => $results,
        'stats'    => $stats,
    );
}

$GLOBALS['wp_object_cache_original'] = isset( $GLOBALS['wp_object_cache'] ) ? $GLOBALS['wp_object_cache'] : null;
$iterations = max( 10, $iterations );
$warmup = max( 0, min( $warmup, $iterations ) );

$scenarios = array();

// 1. Postgres object cache (the active drop-in).
$GLOBALS['pgcache_bench_config'] = new \PgCache\Config( array(), array() );
$pg_cache = new WP_Object_Cache( new \PgCache\Config( array(), array() ), $GLOBALS['wpdb'], is_multisite(), get_current_blog_id() );
$scenarios[] = pgcache_bench_run( 'postgres (persistent)', $pg_cache, $iterations, $warmup );

// 2. In-memory runtime-only cache, equivalent to WordPress's default cache.
$mem_cache = new WP_Object_Cache( new \PgCache\Config( array( 'enabled' => true, 'persistent' => false ), array() ), $GLOBALS['wpdb'], is_multisite(), get_current_blog_id() );
$scenarios[] = pgcache_bench_run( 'memory (runtime-only)', $mem_cache, $iterations, $warmup );

// 3. Cache disabled: every get misses, every write is a no-op.
$off_cache = new WP_Object_Cache( new \PgCache\Config( array( 'enabled' => false ), array() ), $GLOBALS['wpdb'], is_multisite(), get_current_blog_id() );
$scenarios[] = pgcache_bench_run( 'disabled', $off_cache, $iterations, $warmup );

// Restore the real cache object.
if ( isset( $GLOBALS['wp_object_cache_original'] ) ) {
    $GLOBALS['wp_object_cache'] = $GLOBALS['wp_object_cache_original'];
}

echo "Postgres Cache benchmark\n";
echo 'Iterations: ' . $iterations . ', warmup: ' . $warmup . "\n";
echo 'WordPress ' . get_bloginfo( 'version' ) . ', PHP ' . PHP_VERSION . "\n\n";
printf( "%-24s %-18s %10s %10s %10s %10s %9s %9s\n", 'Scenario', 'Operation', 'avg us', 'p50 us', 'p95 us', 'queries', 'q/op', 'hit rate' );
foreach ( $scenarios as $scenario ) {
    foreach ( $scenario['ops'] as $op ) {
        printf(
            "%-24s %-18s %10.2f %10.2f %10.2f %10d %9.2f %8.1f%%\n",
            $scenario['scenario'],
            $op['op'],
            $op['avg_us'],
            $op['p50_us'],
            $op['p95_us'],
            $op['queries'],
            $op['queries_op'],
            $op['hit_rate'] * 100
        );
    }
    echo "\n";
}

// Machine-readable JSON for pasting into docs.
$json = array(
    'iterations' => $iterations,
    'warmup'     => $warmup,
    'wordpress'  => get_bloginfo( 'version' ),
    'php'        => PHP_VERSION,
    'scenarios'  => $scenarios,
);
$json_file = getenv( 'PGCACHE_BENCH_JSON' );
if ( $json_file ) {
    file_put_contents( $json_file, wp_json_encode( $json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
    echo 'JSON written to ' . $json_file . "\n";
}
