<?php
/**
 * Activation and schema management for Postgres Cache for WordPress.
 */

namespace PgCache;

if ( ! defined( 'ABSPATH' ) && ! defined( 'PGCACHE_CLI' ) ) {
    exit;
}

class Installer {

    public static function schema_option() {
        return 'pgcache_schema_version';
    }

    /**
     * Install or upgrade the cache table. Runs only on activation and when
     * the schema version changes, never on every request.
     */
    public static function install_schema( $wpdb = null, $config = null ) {
        if ( ! Dependency::is_pg4wp_available() ) {
            return false;
        }
        if ( null === $wpdb ) {
            global $wpdb;
        }
        if ( null === $config ) {
            $config = new Config();
        }
        $store = new Store( $wpdb, $config );
        if ( ! $store->create_table() ) {
            return false;
        }
        if ( function_exists( 'update_option' ) ) {
            update_option( self::schema_option(), $config->schema_version(), true );
        }
        return true;
    }

    /**
     * Copy the drop-in into wp-content/object-cache.php. Returns true when the
     * file is in place.
     */
    public static function install_dropin() {
        if ( ! defined( 'WP_CONTENT_DIR' ) ) {
            return false;
        }
        $source = PGCACHE_PLUGIN_DIR . 'object-cache.php';
        $target = WP_CONTENT_DIR . '/object-cache.php';
        if ( realpath( $source ) === realpath( $target ) ) {
            return true;
        }
        if ( ! is_readable( $source ) ) {
            return false;
        }
        $content = file_get_contents( $source );
        if ( false === $content ) {
            return false;
        }
        $written = @file_put_contents( $target, $content );
        return false !== $written;
    }

    /**
     * Remove our drop-in on deactivation, but never remove a drop-in that
     * belongs to another cache plugin.
     */
    public static function remove_dropin() {
        if ( ! defined( 'WP_CONTENT_DIR' ) ) {
            return false;
        }
        $target = WP_CONTENT_DIR . '/object-cache.php';
        if ( ! is_readable( $target ) ) {
            return true;
        }
        $content = file_get_contents( $target );
        if ( false === $content || false === strpos( $content, 'Postgres Object Cache Drop-In' ) ) {
            return false;
        }
        return @unlink( $target );
    }
}
