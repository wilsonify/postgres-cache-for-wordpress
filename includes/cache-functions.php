<?php
/**
 * WordPress object cache API functions for the Postgres Cache drop-in.
 *
 * These functions delegate to the global WP_Object_Cache instance, which is
 * defined by includes/class-wp-object-cache.php.
 */

if ( ! defined( 'ABSPATH' ) && ! defined( 'PGCACHE_CLI' ) ) {
    exit;
}

function wp_cache_init() {
    $GLOBALS['wp_object_cache'] = new WP_Object_Cache();
}

function wp_cache_add( $key, $data, $group = '', $expire = 0 ) {
    global $wp_object_cache;
    return $wp_object_cache->add( $key, $data, $group, (int) $expire );
}

function wp_cache_add_multiple( array $data, $group = '', $expire = 0 ) {
    global $wp_object_cache;
    return $wp_object_cache->add_multiple( $data, $group, (int) $expire );
}

function wp_cache_replace( $key, $data, $group = '', $expire = 0 ) {
    global $wp_object_cache;
    return $wp_object_cache->replace( $key, $data, $group, (int) $expire );
}

function wp_cache_set( $key, $data, $group = '', $expire = 0 ) {
    global $wp_object_cache;
    return $wp_object_cache->set( $key, $data, $group, (int) $expire );
}

function wp_cache_set_multiple( array $data, $group = '', $expire = 0 ) {
    global $wp_object_cache;
    return $wp_object_cache->set_multiple( $data, $group, (int) $expire );
}

function wp_cache_get( $key, $group = '', $force = false, &$found = null ) {
    global $wp_object_cache;
    return $wp_object_cache->get( $key, $group, $force, $found );
}

function wp_cache_get_multiple( $keys, $group = '', $force = false ) {
    global $wp_object_cache;
    return $wp_object_cache->get_multiple( $keys, $group, $force );
}

function wp_cache_delete( $key, $group = '' ) {
    global $wp_object_cache;
    return $wp_object_cache->delete( $key, $group );
}

function wp_cache_delete_multiple( array $keys, $group = '' ) {
    global $wp_object_cache;
    return $wp_object_cache->delete_multiple( $keys, $group );
}

function wp_cache_incr( $key, $offset = 1, $group = '' ) {
    global $wp_object_cache;
    return $wp_object_cache->incr( $key, $offset, $group );
}

function wp_cache_decr( $key, $offset = 1, $group = '' ) {
    global $wp_object_cache;
    return $wp_object_cache->decr( $key, $offset, $group );
}

function wp_cache_flush() {
    global $wp_object_cache;
    return $wp_object_cache->flush();
}

function wp_cache_flush_runtime() {
    global $wp_object_cache;
    return $wp_object_cache->flush_runtime();
}

function wp_cache_flush_group( $group ) {
    global $wp_object_cache;
    return $wp_object_cache->flush_group( $group );
}

function wp_cache_supports( $feature ) {
    global $wp_object_cache;
    return method_exists( $wp_object_cache, 'supports' ) ? $wp_object_cache->supports( $feature ) : false;
}

function wp_cache_close() {
    global $wp_object_cache;
    return method_exists( $wp_object_cache, 'close' ) ? $wp_object_cache->close() : true;
}

function wp_cache_add_global_groups( $groups ) {
    global $wp_object_cache;
    $wp_object_cache->add_global_groups( $groups );
}

function wp_cache_add_non_persistent_groups( $groups ) {
    global $wp_object_cache;
    if ( method_exists( $wp_object_cache, 'add_non_persistent_groups' ) ) {
        $wp_object_cache->add_non_persistent_groups( $groups );
    }
}

function wp_cache_switch_to_blog( $blog_id ) {
    global $wp_object_cache;
    $wp_object_cache->switch_to_blog( $blog_id );
}

function wp_cache_reset() {
    global $wp_object_cache;
    if ( method_exists( $wp_object_cache, 'reset' ) ) {
        $wp_object_cache->reset();
    }
}

/**
 * Extra helper for the CLI, admin and benchmark. Not part of core WordPress.
 */
function wp_cache_get_stats() {
    global $wp_object_cache;
    return method_exists( $wp_object_cache, 'get_stats' ) ? $wp_object_cache->get_stats() : array();
}
