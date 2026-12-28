<?php
/**
 * Plugin Name: Postgres Object Cache Drop-In
 * Plugin URI: https://github.com/wilsonify/postgres-cache-for-wordpress
 * Description: A persistent WordPress object cache stored in PostgreSQL through pg4wp. Drop-in for Postgres Cache for WordPress.
 * Version: 1.0.0
 * Author: Wilsonify
 * License: MIT
 *
 * @package PgCache
 */

defined( 'ABSPATH' ) || exit;

/*
 * This drop-in only takes over when pg4wp (PostgreSQL for WordPress) is loaded.
 * Without pg4wp, WordPress falls back to its default in-memory cache and the
 * plugin shows an admin notice. All cache classes live in the plugin so the
 * drop-in stays a small loader.
 */
if (
    defined( 'PG4WP_ROOT' )
    && defined( 'DB_DRIVER' )
    && 'pgsql' === DB_DRIVER
    && function_exists( 'wpsqli_query' )
    && class_exists( 'wpdb2' )
) {
    $pgcache_dir = defined( 'PGCACHE_PLUGIN_DIR' )
        ? PGCACHE_PLUGIN_DIR
        : WP_CONTENT_DIR . '/plugins/postgres-cache-for-wordpress';

    if ( is_readable( $pgcache_dir . '/includes/autoload.php' ) ) {
        require_once $pgcache_dir . '/includes/autoload.php';
        require_once $pgcache_dir . '/includes/class-wp-object-cache.php';
        require_once $pgcache_dir . '/includes/cache-functions.php';
    }
}
