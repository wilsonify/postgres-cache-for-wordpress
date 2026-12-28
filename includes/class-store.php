<?php
/**
 * PostgreSQL storage for the object cache.
 *
 * All SQL goes through WordPress's $wpdb object (the pg4wp wpdb2 wrapper), so
 * pg4wp's MySQL-to-PostgreSQL translation layer handles every statement. Every
 * public method catches errors and reports a safe result, so a broken cache
 * never stops WordPress.
 */

namespace PgCache;

if ( ! defined( 'ABSPATH' ) && ! defined( 'PGCACHE_CLI' ) ) {
    exit;
}

class Store {

    /** @var \wpdb */
    private $wpdb;

    /** @var Config */
    private $config;

    /** @var string */
    private $table;

    /** @var int Number of SQL errors seen in this request. */
    public $errors = 0;

    /** @var bool True after a SQL error; stops further cache queries this request. */
    private $failed = false;

    public function __construct( $wpdb, Config $config ) {
        $this->wpdb   = $wpdb;
        $this->config = $config;
        $this->table  = $config->qualified_table();
    }

    public function table() {
        return $this->table;
    }

    private function safe_query( $sql ) {
        if ( $this->failed ) {
            return false;
        }
        try {
            $result = $this->wpdb->query( $sql );
            if ( false === $result || '' !== (string) $this->wpdb->last_error ) {
                $this->errors++;
                $this->failed = true;
            }
            return $result;
        } catch ( \Throwable $e ) {
            $this->errors++;
            $this->failed = true;
            return false;
        }
    }

    private function safe_row( $sql ) {
        if ( $this->failed ) {
            return null;
        }
        try {
            $row = $this->wpdb->get_row( $sql, ARRAY_A );
            if ( '' !== (string) $this->wpdb->last_error ) {
                $this->errors++;
                $this->failed = true;
                return null;
            }
            return is_array( $row ) ? $row : null;
        } catch ( \Throwable $e ) {
            $this->errors++;
            $this->failed = true;
            return null;
        }
    }

    private function safe_col( $sql ) {
        if ( $this->failed ) {
            return array();
        }
        try {
            $col = $this->wpdb->get_col( $sql );
            if ( '' !== (string) $this->wpdb->last_error ) {
                $this->errors++;
                $this->failed = true;
                return array();
            }
            return is_array( $col ) ? $col : array();
        } catch ( \Throwable $e ) {
            $this->errors++;
            $this->failed = true;
            return array();
        }
    }

    private function safe_var( $sql ) {
        if ( $this->failed ) {
            return null;
        }
        try {
            $value = $this->wpdb->get_var( $sql );
            if ( '' !== (string) $this->wpdb->last_error ) {
                $this->errors++;
                $this->failed = true;
                return null;
            }
            return $value;
        } catch ( \Throwable $e ) {
            $this->errors++;
            $this->failed = true;
            return null;
        }
    }

    private function prepare( $query, $args ) {
        if ( empty( $args ) ) {
            return $query;
        }
        return $this->wpdb->prepare( $query, $args );
    }

    /**
     * Create the cache table and its indexes, and mark it UNLOGGED so writes
     * skip the PostgreSQL write-ahead log. Cache rows can be lost on a crash.
     */
    public function create_table() {
        $table = $this->table;
        $sql   = "CREATE TABLE IF NOT EXISTS {$table} (
            cache_key varchar(255) NOT NULL,
            cache_group varchar(191) NOT NULL DEFAULT 'default',
            cache_value text NOT NULL,
            expires_at bigint NOT NULL DEFAULT 0,
            created_at bigint NOT NULL DEFAULT 0,
            PRIMARY KEY (cache_key),
            KEY cache_expires (expires_at),
            KEY cache_group (cache_group)
        )";

        $created = $this->safe_query( $sql );
        $unlogged = $this->safe_query( "ALTER TABLE {$table} SET UNLOGGED" );

        return false !== $created && false !== $unlogged;
    }

    /**
     * True when the table exists.
     */
    public function table_exists() {
        $sql  = $this->prepare(
            "SELECT c.relname FROM pg_class c WHERE c.relname = %s AND c.relkind IN ('r', 'p') LIMIT 1",
            array( $this->table )
        );
        $name = $this->safe_var( $sql );
        if ( is_string( $name ) && trim( $name ) === $this->table ) {
            return true;
        }
        // Fallback: a harmless select catches tables the catalog query misses.
        $probe = $this->safe_query( "SELECT 1 FROM {$this->table} LIMIT 1" );
        return false !== $probe;
    }

    /**
     * True when PostgreSQL reports the table as unlogged.
     */
    public function is_unlogged() {
        $sql = $this->prepare(
            'SELECT relpersistence FROM pg_class WHERE relname = %s',
            array( $this->table )
        );
        return 'u' === $this->safe_var( $sql );
    }

    /**
     * @return array|null ['cache_value' => string, 'expires_at' => int]
     */
    public function fetch( $cache_key ) {
        $sql = $this->prepare(
            "SELECT cache_value, expires_at FROM {$this->table} WHERE cache_key = %s LIMIT 1",
            array( $cache_key )
        );
        $row = $this->safe_row( $sql );
        if ( ! is_array( $row ) || ! isset( $row['cache_value'] ) ) {
            return null;
        }
        return array(
            'cache_value' => (string) $row['cache_value'],
            'expires_at'  => isset( $row['expires_at'] ) ? (int) $row['expires_at'] : 0,
        );
    }

    /**
     * Insert or replace a row (postgres UPSERT through pg4wp's REPLACE INTO
     * translation to INSERT ... ON CONFLICT DO UPDATE).
     */
    public function upsert( $cache_key, $group, $encoded_value, $expires_at, $created_at ) {
        $sql = $this->prepare(
            "REPLACE INTO {$this->table} (cache_key, cache_group, cache_value, expires_at, created_at) VALUES (%s, %s, %s, %d, %d)",
            array( $cache_key, $group, $encoded_value, (int) $expires_at, (int) $created_at )
        );
        $result = $this->safe_query( $sql );
        return false !== $result;
    }

    /**
     * Insert only when no row exists. Returns true when the row was added.
     */
    public function insert_if_absent( $cache_key, $group, $encoded_value, $expires_at, $created_at ) {
        $sql = $this->prepare(
            "INSERT IGNORE INTO {$this->table} (cache_key, cache_group, cache_value, expires_at, created_at) VALUES (%s, %s, %s, %d, %d)",
            array( $cache_key, $group, $encoded_value, (int) $expires_at, (int) $created_at )
        );
        $result = $this->safe_query( $sql );
        return false !== $result && (int) $result > 0;
    }

    /**
     * Replace an existing row. Returns true when a row was changed.
     */
    public function update_existing( $cache_key, $group, $encoded_value, $expires_at ) {
        $sql = $this->prepare(
            "UPDATE {$this->table} SET cache_group = %s, cache_value = %s, expires_at = %d WHERE cache_key = %s",
            array( $group, $encoded_value, (int) $expires_at, $cache_key )
        );
        $result = $this->safe_query( $sql );
        return false !== $result && (int) $result > 0;
    }

    /**
     * Compare-and-swap update for incr/decr. Returns true when the row still
     * held $old_value and was updated.
     */
    public function swap_value( $cache_key, $old_value, $new_value, $expires_at ) {
        $sql = $this->prepare(
            "UPDATE {$this->table} SET cache_value = %s, expires_at = %d WHERE cache_key = %s AND cache_value = %s",
            array( $new_value, (int) $expires_at, $cache_key, $old_value )
        );
        $result = $this->safe_query( $sql );
        return false !== $result && (int) $result > 0;
    }

    public function delete( $cache_key ) {
        $sql = $this->prepare(
            "DELETE FROM {$this->table} WHERE cache_key = %s",
            array( $cache_key )
        );
        $result = $this->safe_query( $sql );
        return false !== $result && (int) $result > 0;
    }

    public function delete_if_expired( $cache_key, $now ) {
        $sql = $this->prepare(
            "DELETE FROM {$this->table} WHERE cache_key = %s AND expires_at > 0 AND expires_at <= %d",
            array( $cache_key, (int) $now )
        );
        $result = $this->safe_query( $sql );
        return false !== $result && (int) $result > 0;
    }

    public function delete_if_value( $cache_key, $encoded_value ) {
        $sql = $this->prepare(
            "DELETE FROM {$this->table} WHERE cache_key = %s AND cache_value = %s",
            array( $cache_key, $encoded_value )
        );
        $result = $this->safe_query( $sql );
        return false !== $result && (int) $result > 0;
    }

    /**
     * @param string[] $cache_keys
     */
    public function delete_many( $cache_keys ) {
        $cache_keys = array_values( array_filter( array_map( 'strval', $cache_keys ), 'strlen' ) );
        if ( empty( $cache_keys ) ) {
            return true;
        }
        $placeholders = implode( ', ', array_fill( 0, count( $cache_keys ), '%s' ) );
        $sql          = $this->prepare(
            "DELETE FROM {$this->table} WHERE cache_key IN ({$placeholders})",
            $cache_keys
        );
        return false !== $this->safe_query( $sql );
    }

    public function delete_group( $group ) {
        $sql = $this->prepare(
            "DELETE FROM {$this->table} WHERE cache_group = %s",
            array( (string) $group )
        );
        return false !== $this->safe_query( $sql );
    }

    public function delete_expired( $now ) {
        $sql = $this->prepare(
            "DELETE FROM {$this->table} WHERE expires_at > 0 AND expires_at <= %d",
            array( (int) $now )
        );
        return false !== $this->safe_query( $sql );
    }

    public function flush() {
        return false !== $this->safe_query( "DELETE FROM {$this->table}" );
    }

    public function count() {
        $value = $this->safe_var( "SELECT COUNT(*) FROM {$this->table}" );
        return null === $value ? 0 : (int) $value;
    }

    /**
     * Soft cap: keep the newest $max_rows rows and remove the oldest.
     * Returns the number of removed rows.
     */
    public function trim_to_max( $max_rows ) {
        $max_rows = max( 1, (int) $max_rows );
        $count    = $this->count();
        if ( $count <= $max_rows ) {
            return 0;
        }
        $excess = $count - $max_rows;
        $keys   = $this->safe_col(
            $this->prepare(
                "SELECT cache_key FROM {$this->table} ORDER BY expires_at ASC, created_at ASC LIMIT %d",
                array( $excess )
            )
        );
        if ( empty( $keys ) ) {
            return 0;
        }
        $this->delete_many( $keys );
        return count( $keys );
    }

    /**
     * Table statistics for the admin/CLI.
     */
    public function stats() {
        $count  = $this->count();
        $max    = $this->safe_var( "SELECT MAX(expires_at) FROM {$this->table}" );
        $oldest = $this->safe_var( "SELECT MIN(created_at) FROM {$this->table}" );
        return array(
            'table'        => $this->table,
            'rows'         => (int) $count,
            'max_expiry'   => null === $max ? 0 : (int) $max,
            'oldest_row'   => null === $oldest ? 0 : (int) $oldest,
        );
    }
}
