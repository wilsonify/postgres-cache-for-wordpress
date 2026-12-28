<?php
/**
 * Configuration for Postgres Cache for WordPress.
 *
 * Precedence: a constant or environment variable named PGCACHE_* wins, then
 * the matching WordPress filter, then the WordPress option, then the default.
 * Options are read once per request by the cache object.
 */

namespace PgCache;

if ( ! defined( 'ABSPATH' ) && ! defined( 'PGCACHE_CLI' ) ) {
    exit;
}

class Config {

    /** @var array|null Test/custom option values keyed by short name. */
    private $options;

    /** @var array|null Test/custom environment values keyed by PGCACHE_* name. */
    private $env;

    /** @var callable|null Test/custom filter callback. */
    private $filter;

    /** @var array Resolved option values for this request. */
    private $resolved_options = array();

    /**
     * @param array|null    $options Optional option map (short name => value).
     * @param array|null    $env     Optional env map (PGCACHE_* => value).
     * @param callable|null $filter  Optional filter callback($tag, $value).
     */
    public function __construct( $options = null, $env = null, $filter = null ) {
        $this->options = is_array( $options ) ? $options : null;
        $this->env     = is_array( $env ) ? $env : null;
        $this->filter  = is_callable( $filter ) ? $filter : null;
    }

    public static function defaults() {
        return array(
            'enabled'           => true,
            'persistent'        => true,
            'table'             => 'cache_entries',
            'prefix'            => '',
            'default_ttl'       => 3600,
            'max_rows'          => 10000,
            'cleanup_interval'  => 300,
        );
    }

    private function bool_value( $value ) {
        if ( is_bool( $value ) ) {
            return $value;
        }
        $value = strtolower( trim( (string) $value ) );
        if ( in_array( $value, array( '1', 'true', 'yes', 'on' ), true ) ) {
            return true;
        }
        if ( in_array( $value, array( '0', 'false', 'no', 'off', '' ), true ) ) {
            return false;
        }
        return (bool) $value;
    }

    private function option( $option_name, $default ) {
        if ( null !== $this->options ) {
            return array_key_exists( $option_name, $this->options ) ? $this->options[ $option_name ] : $default;
        }
        // Read directly from the options table. This runs while WordPress
        // builds the object cache, before get_option() can safely use it.
        $key = 'pgcache_' . $option_name;
        if ( array_key_exists( $key, $this->resolved_options ) ) {
            return $this->resolved_options[ $key ];
        }
        $value = $default;
        global $wpdb;
        if ( is_object( $wpdb ) && ! empty( $wpdb->options ) && method_exists( $wpdb, 'get_var' ) && method_exists( $wpdb, 'prepare' ) ) {
            $raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $key ) );
            if ( null !== $raw ) {
                $value = function_exists( 'maybe_unserialize' ) ? maybe_unserialize( $raw ) : $raw;
            }
        }
        $this->resolved_options[ $key ] = $value;
        return $value;
    }

    private function env( $name ) {
        if ( null !== $this->env ) {
            return array_key_exists( $name, $this->env ) ? $this->env[ $name ] : null;
        }
        $value = getenv( $name );
        return false === $value || '' === $value ? null : $value;
    }

    private function filter( $tag, $value ) {
        if ( null !== $this->filter ) {
            return call_user_func( $this->filter, $tag, $value );
        }
        if ( function_exists( 'apply_filters' ) ) {
            return apply_filters( $tag, $value );
        }
        return $value;
    }

    private function resolve( $short, $default ) {
        $const = 'PGCACHE_' . strtoupper( $short );
        if ( defined( $const ) ) {
            return constant( $const );
        }

        $env = $this->env( $const );
        if ( null !== $env ) {
            return $env;
        }

        $option = $this->option( $short, null );
        if ( null === $option || '' === $option ) {
            $option = $default;
        }

        return $this->filter( 'pgcache_' . $short, $option );
    }

    public function enabled() {
        return $this->bool_value( $this->resolve( 'enabled', true ) );
    }

    public function persistent() {
        return $this->bool_value( $this->resolve( 'persistent', true ) );
    }

    public function table_name() {
        $name = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $this->resolve( 'table', 'cache_entries' ) );
        if ( '' === $name ) {
            $name = 'cache_entries';
        }
        return $name;
    }

    public function prefix() {
        return (string) $this->resolve( 'prefix', '' );
    }

    public function default_ttl() {
        $value = (int) $this->resolve( 'default_ttl', 3600 );
        return max( 0, $value );
    }

    public function max_rows() {
        $value = (int) $this->resolve( 'max_rows', 10000 );
        return max( 100, $value );
    }

    public function cleanup_interval() {
        $value = (int) $this->resolve( 'cleanup_interval', 300 );
        return max( 30, $value );
    }

    /**
     * Full table name including the WordPress table prefix.
     */
    public function full_table_name() {
        global $wpdb;
        $prefix = ( is_object( $wpdb ) && isset( $wpdb->prefix ) ) ? $wpdb->prefix : 'wp_';
        return $prefix . $this->table_name();
    }

    /**
     * Full table name for the current blog without a per-site suffix. All
     * cache rows live in one prefixed table; blog isolation is in cache_key.
     */
    public function qualified_table() {
        global $wpdb;
        $name = $this->full_table_name();
        if ( is_object( $wpdb ) && method_exists( $wpdb, 'prepare' ) ) {
            // Table names cannot be bound, but they were filtered to [A-Za-z0-9_].
            return $name;
        }
        return $name;
    }

    public function schema_version() {
        return defined( 'PGCACHE_SCHEMA_VERSION' ) ? (int) PGCACHE_SCHEMA_VERSION : 1;
    }
}
