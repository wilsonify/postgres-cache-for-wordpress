<?php
/**
 * WP-CLI commands: wp pgcache flush|cleanup|stats|status.
 */

namespace PgCache;

if ( ! defined( 'ABSPATH' ) && ! defined( 'PGCACHE_CLI' ) ) {
    exit;
}

class CliCommand {

    private function stats_lines() {
        global $wp_object_cache;
        if ( ! is_object( $wp_object_cache ) || ! method_exists( $wp_object_cache, 'get_stats' ) ) {
            \WP_CLI::error( 'Postgres Cache is not loaded as the object cache drop-in.' );
        }
        return $wp_object_cache->get_stats();
    }

    /**
     * Flush all cached objects.
     *
     * ## EXAMPLES
     *
     *     wp pgcache flush
     */
    public function flush() {
        $ok = wp_cache_flush();
        if ( ! $ok ) {
            \WP_CLI::error( 'Cache flush failed; see the cache stats for errors.' );
        }
        \WP_CLI::success( 'Object cache flushed.' );
    }

    /**
     * Remove expired rows and enforce the max rows soft cap now.
     *
     * ## EXAMPLES
     *
     *     wp pgcache cleanup
     */
    public function cleanup() {
        global $wp_object_cache;
        if ( ! is_object( $wp_object_cache ) ) {
            \WP_CLI::error( 'Object cache is not initialized.' );
        }
        if ( method_exists( $wp_object_cache, 'cleanup' ) ) {
            $result = $wp_object_cache->cleanup();
            \WP_CLI::line( 'Rows before: ' . $result['rows_before'] );
            \WP_CLI::line( 'Expired removed: ' . $result['expired'] );
            \WP_CLI::line( 'Trimmed over cap: ' . $result['trimmed'] );
            \WP_CLI::line( 'Rows after: ' . $result['rows_after'] );
            \WP_CLI::success( 'Cache cleanup complete.' );
            return;
        }
        global $wpdb;
        $config = new Config();
        $store  = new Store( $wpdb, $config );
        $store->delete_expired( time() );
        $store->trim_to_max( $config->max_rows() );
        \WP_CLI::success( 'Cache cleanup complete.' );
    }

    /**
     * Show cache statistics for this request and the cache table.
     *
     * ## EXAMPLES
     *
     *     wp pgcache stats
     */
    public function stats() {
        $stats = $this->stats_lines();
        foreach ( $stats as $key => $value ) {
            if ( is_bool( $value ) ) {
                $value = $value ? 'yes' : 'no';
            }
            \WP_CLI::line( $key . ': ' . $value );
        }
    }

    /**
     * Same as stats, kept as an alias.
     *
     * ## EXAMPLES
     *
     *     wp pgcache status
     */
    public function status() {
        $this->stats();
    }
}
