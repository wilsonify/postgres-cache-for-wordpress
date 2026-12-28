<?php
/**
 * WordPress object cache implementation backed by PostgreSQL through pg4wp.
 *
 * Implements the full WP_Object_Cache contract: groups, global groups,
 * non-persistent groups, multisite blog prefixes, runtime memory cache,
 * lazy expiry, and graceful fallback on storage errors.
 */

if ( ! defined( 'ABSPATH' ) && ! defined( 'PGCACHE_CLI' ) ) {
    exit;
}

class WP_Object_Cache {

    /** @var array Runtime cache, grouped by group and namespaced key. */
    private $cache = array();

    public $cache_hits = 0;

    public $cache_misses = 0;

    /** @var array Groups that must never be written to PostgreSQL. */
    private $non_persistent_groups = array();

    /** @var array Compatibility alias used by WordPress multisite code. */
    public $no_mc_groups = array();

    /** @var array Global group names. */
    protected $global_groups = array();

    /** @var string */
    private $blog_prefix = '';

    /** @var bool */
    private $multisite = false;

    /** @var \PgCache\Config */
    private $config;

    /** @var \PgCache\Store|null */
    private $store;

    /** @var \wpdb|null */
    private $wpdb;

    /** @var int */
    private $blog_id = 1;

    /** @var bool */
    private $persistent = false;

    /** @var bool */
    private $enabled = false;

    /** @var int */
    private $writes_since_cleanup = 0;

    /** @var array Feature flags. */
    private $supports = array(
        'add_multiple'    => true,
        'set_multiple'    => true,
        'get_multiple'    => true,
        'delete_multiple' => true,
        'flush_runtime'   => true,
        'flush_group'     => true,
    );

    /**
     * @param \PgCache\Config|null $config Optional for tests.
     * @param \wpdb|null           $wpdb   Optional for tests.
     * @param bool|null            $multisite Optional for tests.
     * @param int|null             $blog_id   Optional for tests.
     */
    public function __construct( $config = null, $wpdb = null, $multisite = null, $blog_id = null ) {
        if ( null === $config ) {
            $config = new \PgCache\Config();
        }
        $this->config = $config;

        if ( null === $wpdb ) {
            global $wpdb;
        } else {
            $GLOBALS['pgcache_test_wpdb'] = $wpdb;
            $wpdb = $wpdb;
        }
        $this->wpdb = $wpdb;

        if ( null === $multisite ) {
            $multisite = function_exists( 'is_multisite' ) ? is_multisite() : false;
        }
        $this->multisite = (bool) $multisite;

        if ( null === $blog_id ) {
            $blog_id = function_exists( 'get_current_blog_id' ) ? get_current_blog_id() : 1;
        }
        $this->blog_id     = (int) $blog_id;
        $this->blog_prefix = $this->multisite ? $this->blog_id . ':' : '';

        $this->enabled = $config->enabled();
        $this->persistent = $this->enabled && $config->persistent() && \PgCache\Dependency::is_pg4wp_available() && is_object( $this->wpdb );

        if ( $this->persistent ) {
            try {
                $this->store = new \PgCache\Store( $this->wpdb, $config );
            } catch ( \Throwable $e ) {
                $this->store = null;
                $this->persistent = false;
            }
        }
    }

    /**
     * Re-read settings after plugins load so filters and saved options apply.
     */
    public function refresh_config() {
        $config     = new \PgCache\Config();
        $enabled    = $config->enabled();
        $persistent = $enabled && $config->persistent() && \PgCache\Dependency::is_pg4wp_available() && is_object( $this->wpdb );
        $changed    = $config->qualified_table() !== $this->config->qualified_table()
            || $config->prefix() !== $this->config->prefix();

        $this->config     = $config;
        $this->enabled    = $enabled;
        $this->persistent = $persistent;

        if ( ! $persistent ) {
            $this->store = null;
        } elseif ( null === $this->store || $changed ) {
            $this->store = new \PgCache\Store( $this->wpdb, $config );
        }
        if ( $changed ) {
            $this->cache = array();
        }
    }

    /**
     * Magic accessors for backward compatibility with old cache plugins.
     */
    public function __get( $name ) {
        if ( 'global_groups' === $name ) {
            return $this->global_groups;
        }
        if ( 'non_persistent_groups' === $name ) {
            return $this->non_persistent_groups;
        }
        return null;
    }

    public function __set( $name, $value ) {
        if ( 'global_groups' === $name ) {
            $this->global_groups = (array) $value;
        } elseif ( 'non_persistent_groups' === $name ) {
            $this->non_persistent_groups = (array) $value;
        }
    }

    public function __isset( $name ) {
        return 'global_groups' === $name || 'non_persistent_groups' === $name;
    }

    public function __unset( $name ) {
        if ( 'global_groups' === $name ) {
            $this->global_groups = array();
        } elseif ( 'non_persistent_groups' === $name ) {
            $this->non_persistent_groups = array();
        }
    }

    protected function is_valid_key( $key ) {
        if ( is_int( $key ) ) {
            return true;
        }
        if ( is_string( $key ) && trim( $key ) !== '' ) {
            return true;
        }
        if ( function_exists( '_doing_it_wrong' ) ) {
            $type = gettype( $key );
            $message = is_string( $key )
                ? __( 'Cache key must not be an empty string.' )
                : sprintf( __( 'Cache key must be an integer or a non-empty string, %s given.' ), $type );
            _doing_it_wrong( 'WP_Object_Cache::is_valid_key', $message, '6.1.0' );
        }
        return false;
    }

    protected function normalize_group( $group ) {
        if ( empty( $group ) && '0' !== $group ) {
            return 'default';
        }
        return (string) $group;
    }

    /**
     * Full cache key stored in PostgreSQL:
     * [prefix:][group:][blog_id:]key. Long keys are hashed to fit varchar(255).
     */
    protected function build_key( $key, $group ) {
        $id = (string) $key;
        if ( $this->multisite && ! isset( $this->global_groups[ $group ] ) ) {
            $id = $this->blog_prefix . $id;
        }
        $prefix = $this->config->prefix();
        $raw    = ( '' !== $prefix ? $prefix . ':' : '' ) . $group . ':' . $id;
        if ( strlen( $raw ) > 255 ) {
            return 'h:' . hash( 'sha256', $raw );
        }
        return $raw;
    }

    private function is_runtime_only( $group ) {
        return isset( $this->non_persistent_groups[ $group ] )
            || isset( $this->no_mc_groups[ $group ] )
            || ! $this->persistent;
    }

    private function &runtime_bucket( $group ) {
        if ( ! isset( $this->cache[ $group ] ) ) {
            $this->cache[ $group ] = array();
        }
        return $this->cache[ $group ];
    }

    private function runtime_exists( $id, $group ) {
        return isset( $this->cache[ $group ] ) && array_key_exists( $id, $this->cache[ $group ] );
    }

    private function now() {
        return time();
    }

    private function expires_at( $expire ) {
        $expire = (int) $expire;
        if ( $expire <= 0 ) {
            $ttl = $this->config->default_ttl();
            if ( $ttl <= 0 ) {
                return 0;
            }
            return $this->now() + $ttl;
        }
        return $this->now() + $expire;
    }

    private function encode( $data ) {
        try {
            $serialized = serialize( $data );
        } catch ( \Throwable $e ) {
            return false;
        }
        return 'b:' . base64_encode( $serialized );
    }

    /**
     * @return array [bool $ok, mixed $value]
     */
    private function decode( $stored ) {
        if ( ! is_string( $stored ) || 0 !== strpos( $stored, 'b:' ) ) {
            return array( false, null );
        }
        $decoded = base64_decode( substr( $stored, 2 ), true );
        if ( false === $decoded ) {
            return array( false, null );
        }
        try {
            $value = @unserialize( $decoded, array( 'allowed_classes' => true ) );
        } catch ( \Throwable $e ) {
            return array( false, null );
        }
        if ( false === $value && 'b:0;' !== $decoded ) {
            return array( false, null );
        }
        return array( true, $value );
    }

    private function return_value( $value ) {
        if ( is_object( $value ) ) {
            return clone $value;
        }
        return $value;
    }

    /**
     * Read from PostgreSQL, applying lazy expiry and corruption cleanup.
     *
     * @return array [bool $hit, mixed $value]
     */
    private function store_get( $id, $group ) {
        if ( null === $this->store || $this->is_runtime_only( $group ) ) {
            return array( false, null );
        }
        $row = $this->store->fetch( $id );
        if ( null === $row ) {
            return array( false, null );
        }
        $expires = (int) $row['expires_at'];
        if ( $expires > 0 && $expires <= $this->now() ) {
            $this->store->delete_if_expired( $id, $this->now() );
            return array( false, null );
        }
        list( $ok, $value ) = $this->decode( $row['cache_value'] );
        if ( ! $ok ) {
            $this->store->delete_if_value( $id, $row['cache_value'] );
            return array( false, null );
        }
        return array( true, $value );
    }

    private function maybe_cleanup() {
        $this->writes_since_cleanup++;
        if ( null === $this->store ) {
            return;
        }
        // Periodic cleanup on write when WP-Cron is not running (for example
        // during WP-CLI or behind DISABLE_WP_CRON). Cheap threshold check.
        $interval = $this->config->cleanup_interval();
        $threshold = max( 50, (int) floor( $this->config->max_rows() / 10 ) );
        if ( $this->writes_since_cleanup < $threshold ) {
            return;
        }
        $last = function_exists( 'get_transient' ) ? get_transient( 'pgcache_last_cleanup' ) : false;
        if ( false !== $last && ( $this->now() - (int) $last ) < $interval ) {
            $this->writes_since_cleanup = 0;
            return;
        }
        $this->writes_since_cleanup = 0;
        $this->store->delete_expired( $this->now() );
        $this->store->trim_to_max( $this->config->max_rows() );
        if ( function_exists( 'set_transient' ) ) {
            set_transient( 'pgcache_last_cleanup', $this->now(), $interval );
        }
    }

    public function add( $key, $data, $group = 'default', $expire = 0 ) {
        if ( ! $this->enabled ) {
            return false;
        }
        if ( function_exists( 'wp_suspend_cache_addition' ) && wp_suspend_cache_addition() ) {
            return false;
        }
        if ( ! $this->is_valid_key( $key ) ) {
            return false;
        }
        $group = $this->normalize_group( $group );
        $id    = $this->build_key( $key, $group );

        if ( $this->runtime_exists( $id, $group ) ) {
            return false;
        }

        if ( $this->is_runtime_only( $group ) || null === $this->store ) {
            $bucket        = &$this->runtime_bucket( $group );
            $bucket[ $id ] = $data;
            return true;
        }

        // Remove an expired row so the insert can take its place.
        $existing = $this->store->fetch( $id );
        if ( null !== $existing ) {
            $expires = (int) $existing['expires_at'];
            if ( $expires <= 0 || $expires > $this->now() ) {
                return false;
            }
            $this->store->delete_if_expired( $id, $this->now() );
        }

        $encoded = $this->encode( $data );
        if ( false === $encoded ) {
            return false;
        }
        $added = $this->store->insert_if_absent( $id, $group, $encoded, $this->expires_at( $expire ), $this->now() );
        if ( $added ) {
            $bucket        = &$this->runtime_bucket( $group );
            $bucket[ $id ] = $data;
            $this->maybe_cleanup();
        }
        return $added;
    }

    public function add_multiple( array $data, $group = '', $expire = 0 ) {
        $values = array();
        foreach ( $data as $key => $value ) {
            $values[ $key ] = $this->add( $key, $value, $group, $expire );
        }
        return $values;
    }

    public function replace( $key, $data, $group = 'default', $expire = 0 ) {
        if ( ! $this->enabled ) {
            return false;
        }
        if ( ! $this->is_valid_key( $key ) ) {
            return false;
        }
        $group = $this->normalize_group( $group );
        $id    = $this->build_key( $key, $group );

        if ( $this->is_runtime_only( $group ) || null === $this->store ) {
            if ( ! $this->runtime_exists( $id, $group ) ) {
                return false;
            }
            $bucket        = &$this->runtime_bucket( $group );
            $bucket[ $id ] = $data;
            return true;
        }

        $existing = $this->store->fetch( $id );
        if ( null === $existing ) {
            return false;
        }
        $expires = (int) $existing['expires_at'];
        if ( $expires > 0 && $expires <= $this->now() ) {
            $this->store->delete_if_expired( $id, $this->now() );
            unset( $this->cache[ $group ][ $id ] );
            return false;
        }

        $encoded = $this->encode( $data );
        if ( false === $encoded ) {
            return false;
        }
        $updated = $this->store->update_existing( $id, $group, $encoded, $this->expires_at( $expire ) );
        if ( $updated ) {
            $bucket        = &$this->runtime_bucket( $group );
            $bucket[ $id ] = $data;
            $this->maybe_cleanup();
        }
        return $updated;
    }

    public function set( $key, $data, $group = 'default', $expire = 0 ) {
        if ( ! $this->enabled ) {
            return false;
        }
        if ( ! $this->is_valid_key( $key ) ) {
            return false;
        }
        $group = $this->normalize_group( $group );
        $id    = $this->build_key( $key, $group );

        if ( $this->is_runtime_only( $group ) || null === $this->store ) {
            $bucket        = &$this->runtime_bucket( $group );
            $bucket[ $id ] = $data;
            return true;
        }

        $encoded = $this->encode( $data );
        if ( false === $encoded ) {
            return false;
        }
        $result = $this->store->upsert( $id, $group, $encoded, $this->expires_at( $expire ), $this->now() );
        if ( $result ) {
            $bucket        = &$this->runtime_bucket( $group );
            $bucket[ $id ] = $data;
            $this->maybe_cleanup();
        }
        return $result;
    }

    public function set_multiple( array $data, $group = '', $expire = 0 ) {
        $values = array();
        foreach ( $data as $key => $value ) {
            $values[ $key ] = $this->set( $key, $value, $group, $expire );
        }
        return $values;
    }

    public function get( $key, $group = 'default', $force = false, &$found = null ) {
        if ( ! $this->enabled ) {
            $found = false;
            $this->cache_misses++;
            return false;
        }
        if ( ! $this->is_valid_key( $key ) ) {
            $found = false;
            return false;
        }
        $group = $this->normalize_group( $group );
        $id    = $this->build_key( $key, $group );

        if ( ! $force && $this->runtime_exists( $id, $group ) ) {
            $found = true;
            $this->cache_hits++;
            return $this->return_value( $this->cache[ $group ][ $id ] );
        }

        list( $hit, $value ) = $this->store_get( $id, $group );
        if ( $hit ) {
            $bucket        = &$this->runtime_bucket( $group );
            $bucket[ $id ] = $value;
            $found         = true;
            $this->cache_hits++;
            return $this->return_value( $value );
        }

        $found = false;
        $this->cache_misses++;
        return false;
    }

    public function get_multiple( $keys, $group = 'default', $force = false ) {
        if ( ! $this->enabled ) {
            $values = array();
            foreach ( $keys as $key ) {
                $values[ $key ] = false;
                $this->cache_misses++;
            }
            return $values;
        }
        $group  = $this->normalize_group( $group );
        $values = array();
        $misses = array();
        $ids    = array();

        foreach ( $keys as $key ) {
            if ( ! $this->is_valid_key( $key ) ) {
                $values[ $key ] = false;
                continue;
            }
            $id        = $this->build_key( $key, $group );
            $ids[ $key ] = $id;
            if ( ! $force && $this->runtime_exists( $id, $group ) ) {
                $values[ $key ] = $this->return_value( $this->cache[ $group ][ $id ] );
                $this->cache_hits++;
            } else {
                $misses[ $key ] = $id;
            }
        }

        if ( ! empty( $misses ) ) {
            if ( null === $this->store || $this->is_runtime_only( $group ) ) {
                foreach ( array_keys( $misses ) as $key ) {
                    $values[ $key ] = false;
                    $this->cache_misses++;
                }
            } else {
                $rows = $this->fetch_many_rows( array_values( array_unique( array_values( $misses ) ) ) );
                $now  = $this->now();
                foreach ( $misses as $key => $id ) {
                    if ( isset( $rows[ $id ] ) ) {
                        $row = $rows[ $id ];
                        if ( (int) $row['expires_at'] > 0 && (int) $row['expires_at'] <= $now ) {
                            $this->store->delete_if_expired( $id, $now );
                        } else {
                            list( $ok, $value ) = $this->decode( $row['cache_value'] );
                            if ( $ok ) {
                                $bucket        = &$this->runtime_bucket( $group );
                                $bucket[ $id ] = $value;
                                $values[ $key ] = $this->return_value( $value );
                                $this->cache_hits++;
                                continue;
                            }
                            $this->store->delete_if_value( $id, $row['cache_value'] );
                        }
                    }
                    $values[ $key ] = false;
                    $this->cache_misses++;
                }
            }
        }

        return $values;
    }

    /**
     * Single SQL query for get_multiple. Returns rows keyed by cache_key.
     */
    private function fetch_many_rows( $ids ) {
        if ( empty( $ids ) || null === $this->store ) {
            return array();
        }
        try {
            $placeholders = implode( ', ', array_fill( 0, count( $ids ), '%s' ) );
            $table        = $this->store->table();
            $sql          = $this->wpdb->prepare(
                "SELECT cache_key, cache_value, expires_at FROM {$table} WHERE cache_key IN ({$placeholders})",
                $ids
            );
            $results = $this->wpdb->get_results( $sql, ARRAY_A );
            if ( '' !== (string) $this->wpdb->last_error || ! is_array( $results ) ) {
                $this->store->errors++;
                return array();
            }
            $rows = array();
            foreach ( $results as $row ) {
                if ( isset( $row['cache_key'] ) ) {
                    $rows[ (string) $row['cache_key'] ] = $row;
                }
            }
            return $rows;
        } catch ( \Throwable $e ) {
            $this->store->errors++;
            return array();
        }
    }

    public function delete( $key, $group = 'default', $deprecated = false ) {
        if ( ! $this->enabled ) {
            return false;
        }
        if ( ! $this->is_valid_key( $key ) ) {
            return false;
        }
        $group = $this->normalize_group( $group );
        $id    = $this->build_key( $key, $group );
        $had   = $this->runtime_exists( $id, $group );
        if ( $had ) {
            unset( $this->cache[ $group ][ $id ] );
        }
        if ( $this->is_runtime_only( $group ) || null === $this->store ) {
            return $had;
        }
        $deleted = $this->store->delete( $id );
        return $had || $deleted;
    }

    public function delete_multiple( array $keys, $group = '' ) {
        $values = array();
        foreach ( $keys as $key ) {
            $values[ $key ] = $this->delete( $key, $group );
        }
        return $values;
    }

    private function adjust( $key, $offset, $group, $decrement ) {
        if ( ! $this->enabled ) {
            return false;
        }
        if ( ! $this->is_valid_key( $key ) ) {
            return false;
        }
        $group  = $this->normalize_group( $group );
        $id     = $this->build_key( $key, $group );
        $offset = (int) $offset;

        if ( $this->is_runtime_only( $group ) || null === $this->store ) {
            if ( ! $this->runtime_exists( $id, $group ) ) {
                return false;
            }
            $value = $this->cache[ $group ][ $id ];
            if ( ! is_numeric( $value ) ) {
                $value = 0;
            }
            $value = $decrement ? $value - $offset : $value + $offset;
            if ( $value < 0 ) {
                $value = 0;
            }
            $this->cache[ $group ][ $id ] = $value;
            return $value;
        }

        // Optimistic compare-and-swap loop so concurrent incr/decr do not lose
        // updates without holding a transaction open.
        for ( $attempt = 0; $attempt < 100; $attempt++ ) {
            $row = $this->store->fetch( $id );
            if ( null === $row ) {
                unset( $this->cache[ $group ][ $id ] );
                return false;
            }
            $expires = (int) $row['expires_at'];
            if ( $expires > 0 && $expires <= $this->now() ) {
                $this->store->delete_if_expired( $id, $this->now() );
                unset( $this->cache[ $group ][ $id ] );
                return false;
            }
            list( $ok, $value ) = $this->decode( $row['cache_value'] );
            if ( ! $ok ) {
                $this->store->delete_if_value( $id, $row['cache_value'] );
                unset( $this->cache[ $group ][ $id ] );
                return false;
            }
            if ( ! is_numeric( $value ) ) {
                $value = 0;
            }
            $new_value = $decrement ? $value - $offset : $value + $offset;
            if ( $new_value < 0 ) {
                $new_value = 0;
            }
            $encoded = $this->encode( $new_value );
            if ( false === $encoded ) {
                return false;
            }
            if ( $this->store->swap_value( $id, $row['cache_value'], $encoded, $expires ) ) {
                $bucket        = &$this->runtime_bucket( $group );
                $bucket[ $id ] = $new_value;
                return $new_value;
            }
            // Another writer changed the row; retry with the fresh value.
            usleep( 100 );
        }
        return false;
    }

    public function incr( $key, $offset = 1, $group = 'default' ) {
        return $this->adjust( $key, $offset, $group, false );
    }

    public function decr( $key, $offset = 1, $group = 'default' ) {
        return $this->adjust( $key, $offset, $group, true );
    }

    public function flush() {
        $this->cache = array();
        if ( null === $this->store ) {
            return true;
        }
        return $this->store->flush();
    }

    public function flush_runtime() {
        $this->cache = array();
        return true;
    }

    public function flush_group( $group ) {
        $group = $this->normalize_group( $group );
        unset( $this->cache[ $group ] );
        if ( null === $this->store || isset( $this->non_persistent_groups[ $group ] ) ) {
            return true;
        }
        return $this->store->delete_group( $group );
    }

    /**
     * Remove expired rows and enforce the soft row cap NOW.
     */
    public function cleanup() {
        if ( null === $this->store ) {
            return array( 'expired_before' => 0, 'removed' => 0 );
        }
        $before = $this->store->count();
        $this->store->delete_expired( $this->now() );
        $removed = 0;
        $after   = $this->store->count();
        if ( $after > $this->config->max_rows() ) {
            $removed = $this->store->trim_to_max( $this->config->max_rows() );
        }
        return array(
            'rows_before' => $before,
            'expired'     => max( 0, $before - $after ),
            'trimmed'     => $removed,
            'rows_after'  => $this->store->count(),
        );
    }

    public function add_global_groups( $groups ) {
        foreach ( (array) $groups as $group ) {
            $this->global_groups[ (string) $group ] = true;
        }
    }

    public function add_non_persistent_groups( $groups ) {
        foreach ( (array) $groups as $group ) {
            $group = (string) $group;
            $this->non_persistent_groups[ $group ] = true;
            $this->no_mc_groups[ $group ] = true;
        }
    }

    public function switch_to_blog( $blog_id ) {
        $this->blog_id     = (int) $blog_id;
        $this->blog_prefix = $this->multisite ? $this->blog_id . ':' : '';
        // Drop runtime values from the previous blog; global groups stay.
        foreach ( array_keys( $this->cache ) as $group ) {
            if ( ! isset( $this->global_groups[ $group ] ) ) {
                unset( $this->cache[ $group ] );
            }
        }
    }

    /**
     * Old name for switch_to_blog kept for compatibility.
     */
    public function switch_blog( $blog_id ) {
        $this->switch_to_blog( $blog_id );
    }

    public function reset() {
        $this->switch_to_blog( $this->blog_id );
        if ( function_exists( '_deprecated_function' ) ) {
            _deprecated_function( __FUNCTION__, '3.5.0', 'WP_Object_Cache::switch_to_blog()' );
        }
    }

    public function supports( $feature ) {
        return ! empty( $this->supports[ $feature ] );
    }

    public function close() {
        return true;
    }

    public function stats() {
        echo '<p>';
        echo '<strong>Cache Hits:</strong> ' . (int) $this->cache_hits . '<br />';
        echo '<strong>Cache Misses:</strong> ' . (int) $this->cache_misses . '<br />';
        echo '</p>';
    }

    /**
     * Structured stats for WP-CLI, the benchmark and Site Health.
     */
    public function get_stats() {
        $hits   = (int) $this->cache_hits;
        $misses = (int) $this->cache_misses;
        $total  = $hits + $misses;
        $stats  = array(
            'hits'      => $hits,
            'misses'    => $misses,
            'hit_rate'  => $total > 0 ? round( $hits / $total, 4 ) : 0.0,
            'enabled'   => $this->enabled,
            'persistent'=> $this->persistent,
            'errors'    => null !== $this->store ? $this->store->errors : 0,
            'groups'    => count( $this->cache ),
        );
        if ( null !== $this->store ) {
            $store_stats          = $this->store->stats();
            $stats['table']       = $store_stats['table'];
            $stats['rows']        = $store_stats['rows'];
            $stats['max_expiry']  = $store_stats['max_expiry'];
            $stats['unlogged']    = $this->store->is_unlogged();
        }
        return $stats;
    }
}
