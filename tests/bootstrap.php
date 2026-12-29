<?php
/**
 * Unit test bootstrap: WordPress stubs and pg4wp markers for the plugin.
 */

if ( ! defined( 'ABSPATH' ) ) {
    define( 'ABSPATH', __DIR__ . '/../' );
}

if ( ! defined( 'PGCACHE_CLI' ) ) {
    define( 'PGCACHE_CLI', true );
}

// Mark pg4wp as loaded so Dependency::is_pg4wp_available() is true when wanted.
define( 'PG4WP_ROOT', '/tmp/pg4wp' );
define( 'DB_DRIVER', 'pgsql' );

function wpsqli_query( $connection, $query, $result_mode = 0 ) {
    return true;
}

class wpdb2 {
    public $prefix = 'wp_';
    public $base_prefix = 'wp_';
    public $options = 'wp_options';
    public $last_error = '';
    public $num_queries = 0;
}

if ( ! defined( 'ARRAY_A' ) ) {
    define( 'ARRAY_A', 'ARRAY_A' );
}
if ( ! defined( 'OBJECT' ) ) {
    define( 'OBJECT', 'OBJECT' );
}

$GLOBALS['pgcache_options'] = array();
$GLOBALS['pgcache_transients'] = array();
$GLOBALS['pgcache_cron'] = array();

function get_option( $name, $default = false ) {
    return array_key_exists( $name, $GLOBALS['pgcache_options'] ) ? $GLOBALS['pgcache_options'][ $name ] : $default;
}

function update_option( $name, $value, $autoload = null ) {
    $GLOBALS['pgcache_options'][ $name ] = $value;
    return true;
}

function delete_option( $name ) {
    unset( $GLOBALS['pgcache_options'][ $name ] );
    return true;
}

function get_transient( $name ) {
    return isset( $GLOBALS['pgcache_transients'][ $name ] ) ? $GLOBALS['pgcache_transients'][ $name ] : false;
}

function set_transient( $name, $value, $expiration = 0 ) {
    $GLOBALS['pgcache_transients'][ $name ] = $value;
    return true;
}

function __( $text, $domain = null ) {
    return $text;
}

function esc_html( $text ) {
    return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}

function is_multisite() {
    return ! empty( $GLOBALS['pgcache_multisite'] );
}

function get_current_blog_id() {
    return isset( $GLOBALS['pgcache_blog_id'] ) ? (int) $GLOBALS['pgcache_blog_id'] : 1;
}

function wp_suspend_cache_addition() {
    return false;
}

function _doing_it_wrong( $function_name, $message, $version ) {
    $GLOBALS['pgcache_doing_it_wrong'][] = array( $function_name, $message, $version );
}

function current_user_can( $capability ) {
    return true;
}

function apply_filters( $tag, $value ) {
    return $value;
}

function add_action( $hook_name, $callback, $priority = 10, $accepted_args = 1 ) {}
function add_filter( $hook_name, $callback, $priority = 10, $accepted_args = 1 ) {}
function wp_next_scheduled( $hook_name, $args = array() ) { return false; }
function wp_schedule_event( $timestamp, $recurrence, $hook_name, $args = array() ) { return true; }
function wp_clear_scheduled_hook( $hook_name, $args = array() ) { return true; }

require_once __DIR__ . '/../includes/autoload.php';
require_once __DIR__ . '/../includes/class-wp-object-cache.php';
require_once __DIR__ . '/../includes/cache-functions.php';

class FakeWpdb extends wpdb2 {
    public $queries = array();
    public $rows = array();
    public $results = array();
    public $vars = array();
    public $cols = array();
    public $return_false = false;

    public function prepare( $query, ...$args ) {
        if ( count( $args ) === 1 && is_array( $args[0] ) ) {
            $args = $args[0];
        }
        $query = str_replace( '%s', "'%s'", $query );
        $query = str_replace( '%d', '%d', $query );
        return @vsprintf( $query, array_map( function ( $arg ) {
            return is_numeric( $arg ) ? $arg : addslashes( (string) $arg );
        }, $args ) );
    }

    public function query( $sql ) {
        $this->num_queries++;
        $this->queries[] = $sql;
        if ( $this->return_false ) {
            $this->last_error = 'forced error';
            return false;
        }
        $this->last_error = '';
        if ( isset( $GLOBALS['pgcache_fake_query_results'][ trim( $sql ) ] ) ) {
            return $GLOBALS['pgcache_fake_query_results'][ trim( $sql ) ];
        }
        return 1;
    }

    public function get_row( $sql, $output = ARRAY_A ) {
        $this->num_queries++;
        $this->queries[] = $sql;
        if ( $this->return_false ) {
            $this->last_error = 'forced error';
            return null;
        }
        $this->last_error = '';
        if ( array_key_exists( 'row', $this->rows ) ) {
            return $this->rows['row'];
        }
        return null;
    }

    public function get_col( $sql ) {
        $this->num_queries++;
        $this->queries[] = $sql;
        return $this->cols;
    }

    public function get_var( $sql ) {
        $this->num_queries++;
        $this->queries[] = $sql;
        if ( $this->return_false ) {
            $this->last_error = 'forced error';
            return null;
        }
        if ( array_key_exists( 'var', $this->vars ) ) {
            return $this->vars['var'];
        }
        return null;
    }

    public function get_results( $sql, $output = ARRAY_A ) {
        $this->num_queries++;
        $this->queries[] = $sql;
        return $this->results;
    }
}
