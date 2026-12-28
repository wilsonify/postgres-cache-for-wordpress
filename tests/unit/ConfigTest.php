<?php

use PHPUnit\Framework\TestCase;
use PgCache\Config;

class ConfigTest extends TestCase {

    public function test_defaults() {
        $config = new Config( array(), array() );
        $this->assertTrue( $config->enabled() );
        $this->assertTrue( $config->persistent() );
        $this->assertSame( 'cache_entries', $config->table_name() );
        $this->assertSame( '', $config->prefix() );
        $this->assertSame( 3600, $config->default_ttl() );
        $this->assertSame( 10000, $config->max_rows() );
        $this->assertSame( 300, $config->cleanup_interval() );
        $this->assertSame( 'wp_cache_entries', $config->full_table_name() );
    }

    public function test_environment_beats_option() {
        $config = new Config(
            array( 'enabled' => false, 'default_ttl' => 10, 'max_rows' => 500 ),
            array( 'PGCACHE_ENABLED' => '1', 'PGCACHE_DEFAULT_TTL' => '7200', 'PGCACHE_MAX_ROWS' => '42' )
        );
        $this->assertTrue( $config->enabled() );
        $this->assertSame( 7200, $config->default_ttl() );
        // max_rows has a floor of 100.
        $this->assertSame( 100, $config->max_rows() );
    }

    public function test_filter_can_override_option() {
        $config = new Config(
            array( 'prefix' => 'option' ),
            array(),
            function ( $tag, $value ) {
                if ( 'pgcache_prefix' === $tag ) {
                    return 'filtered';
                }
                return $value;
            }
        );
        $this->assertSame( 'filtered', $config->prefix() );
    }

    public function test_table_name_is_sanitized() {
        $config = new Config( array( 'table' => 'bad-name; drop table x' ), array() );
        $this->assertSame( 'badnamedroptablex', $config->table_name() );
    }

    public function test_boolean_parsing() {
        foreach ( array( '0', 'false', 'no', 'off', 0, false ) as $false_value ) {
            $config = new Config( array( 'enabled' => $false_value ), array() );
            $this->assertFalse( $config->enabled() );
        }
        foreach ( array( '1', 'true', 'yes', 'on', 1, true ) as $true_value ) {
            $config = new Config( array( 'enabled' => $true_value ), array() );
            $this->assertTrue( $config->enabled() );
        }
    }

    public function test_ttl_and_interval_are_floored() {
        $config = new Config( array( 'default_ttl' => -5, 'cleanup_interval' => 2 ), array() );
        $this->assertSame( 0, $config->default_ttl() );
        $this->assertSame( 30, $config->cleanup_interval() );
    }
}
