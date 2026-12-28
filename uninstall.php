<?php
/**
 * Uninstall Postgres Cache for WordPress: remove options, cron event and table.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

wp_clear_scheduled_hook( 'pgcache_cleanup' );

if ( ! defined( 'PGCACHE_PLUGIN_DIR' ) ) {
    define( 'PGCACHE_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
}
require_once PGCACHE_PLUGIN_DIR . 'includes/autoload.php';

$pgcache_table_option = get_option( 'pgcache_table', 'cache_entries' );
$pgcache_table_option = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $pgcache_table_option );
if ( '' === $pgcache_table_option ) {
    $pgcache_table_option = 'cache_entries';
}

global $wpdb;
if ( isset( $wpdb ) && is_object( $wpdb ) ) {
    $pgcache_table = $wpdb->prefix . $pgcache_table_option;
    $wpdb->query( "DROP TABLE IF EXISTS {$pgcache_table}" );
}

foreach ( array(
    'pgcache_enabled',
    'pgcache_persistent',
    'pgcache_table',
    'pgcache_prefix',
    'pgcache_default_ttl',
    'pgcache_max_rows',
    'pgcache_cleanup_interval',
    'pgcache_schema_version',
) as $pgcache_option ) {
    delete_option( $pgcache_option );
}

if ( defined( 'WP_CONTENT_DIR' ) ) {
    $pgcache_dropin = WP_CONTENT_DIR . '/object-cache.php';
    if ( is_readable( $pgcache_dropin ) ) {
        $pgcache_content = file_get_contents( $pgcache_dropin );
        if ( false !== $pgcache_content && false !== strpos( $pgcache_content, 'Postgres Object Cache Drop-In' ) ) {
            @unlink( $pgcache_dropin );
        }
    }
}
