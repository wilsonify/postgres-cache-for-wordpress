<?php
/**
 * pg4wp dependency check.
 *
 * The cache stores everything through WordPress's $wpdb object and relies on
 * pg4wp to translate that SQL to PostgreSQL. Without pg4wp the cache must stay
 * out of the way and WordPress must keep working with its default cache.
 */

namespace PgCache;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Dependency {

    /**
     * True when pg4wp is loaded and WordPress is using its PostgreSQL driver.
     */
    public static function is_pg4wp_available() {
        if ( ! defined( 'PG4WP_ROOT' ) ) {
            return false;
        }
        if ( ! defined( 'DB_DRIVER' ) || 'pgsql' !== DB_DRIVER ) {
            return false;
        }
        if ( ! function_exists( 'wpsqli_query' ) || ! class_exists( 'wpdb2' ) ) {
            return false;
        }
        return true;
    }

    /**
     * True when the active $wpdb object is pg4wp's PostgreSQL wrapper.
     */
    public static function is_pg4wp_wpdb( $wpdb ) {
        return is_object( $wpdb ) && $wpdb instanceof \wpdb2 && self::is_pg4wp_available();
    }

    public static function missing_message() {
        return __(
            'Postgres Cache for WordPress is active but pg4wp (PostgreSQL for WordPress) is not loaded. The object cache is disabled and WordPress is using its default in-memory cache.',
            'pgcache'
        );
    }
}
