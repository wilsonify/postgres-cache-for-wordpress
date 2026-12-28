<?php

use PHPUnit\Framework\TestCase;
use PgCache\Config;
use PgCache\Store;

class StoreTest extends TestCase {

    protected function setUp(): void {
        $GLOBALS['pgcache_fake_query_results'] = array();
    }

    private function store_with_fake( $wpdb = null ) {
        $wpdb = $wpdb ? $wpdb : new FakeWpdb();
        return array( new Store( $wpdb, new Config( array(), array() ) ), $wpdb );
    }

    public function test_create_table_is_unlogged_and_indexed() {
        list( $store, $wpdb ) = $this->store_with_fake();
        $this->assertTrue( $store->create_table() );
        $create = $wpdb->queries[0];
        $this->assertStringContainsString( 'CREATE TABLE IF NOT EXISTS wp_cache_entries', $create );
        $this->assertStringContainsString( 'cache_key varchar(255)', $create );
        $this->assertStringContainsString( 'PRIMARY KEY (cache_key)', $create );
        $this->assertStringContainsString( 'KEY cache_expires (expires_at)', $create );
        $this->assertStringContainsString( 'KEY cache_group (cache_group)', $create );
        $this->assertSame( 'ALTER TABLE wp_cache_entries SET UNLOGGED', $wpdb->queries[1] );
    }

    public function test_create_table_reports_failure() {
        list( $store, $wpdb ) = $this->store_with_fake();
        $wpdb->return_false = true;
        $this->assertFalse( $store->create_table() );
        $this->assertSame( 2, $store->errors );
    }

    public function test_upsert_uses_replace_into() {
        list( $store, $wpdb ) = $this->store_with_fake();
        $this->assertTrue( $store->upsert( 'g:k', 'g', 'b:abc', 100, 50 ) );
        $this->assertStringStartsWith( "REPLACE INTO wp_cache_entries", $wpdb->queries[0] );
        $this->assertStringContainsString( "'g:k'", $wpdb->queries[0] );
    }

    public function test_insert_if_absent_uses_insert_ignore_and_rows() {
        list( $store, $wpdb ) = $this->store_with_fake();
        $this->assertTrue( $store->insert_if_absent( 'k', 'g', 'b:x', 0, 1 ) );
        $this->assertStringStartsWith( "INSERT IGNORE INTO wp_cache_entries", $wpdb->queries[0] );

        $GLOBALS['pgcache_fake_query_results'] = array();
        $wpdb2 = new FakeWpdb();
        $GLOBALS['pgcache_fake_query_results']["INSERT IGNORE INTO wp_cache_entries (cache_key, cache_group, cache_value, expires_at, created_at) VALUES ('k', 'g', 'b:x', 0, 1)"] = 0;
        $store2 = new Store( $wpdb2, new Config( array(), array() ) );
        $this->assertFalse( $store2->insert_if_absent( 'k', 'g', 'b:x', 0, 1 ) );
    }

    public function test_fetch_returns_row_and_null_on_error() {
        list( $store, $wpdb ) = $this->store_with_fake();
        $wpdb->rows['row'] = array( 'cache_value' => 'b:abc', 'expires_at' => '123' );
        $row = $store->fetch( 'k' );
        $this->assertSame( 'b:abc', $row['cache_value'] );
        $this->assertSame( 123, $row['expires_at'] );

        $wpdb->return_false = true;
        $this->assertNull( $store->fetch( 'k' ) );
        $this->assertGreaterThan( 0, $store->errors );
    }

    public function test_delete_and_group_flush() {
        list( $store, $wpdb ) = $this->store_with_fake();
        $this->assertTrue( $store->delete( 'g:k' ) );
        $this->assertStringContainsString( 'DELETE FROM wp_cache_entries WHERE cache_key', $wpdb->queries[0] );
        $wpdb->queries = array();
        $store->delete_group( 'g' );
        $this->assertStringContainsString( "WHERE cache_group = 'g'", $wpdb->queries[0] );
        $wpdb->queries = array();
        $store->delete_expired( 500 );
        $this->assertStringContainsString( 'expires_at > 0 AND expires_at <= 500', $wpdb->queries[0] );
    }

    public function test_swap_value_checks_old_value() {
        list( $store, $wpdb ) = $this->store_with_fake();
        $this->assertTrue( $store->swap_value( 'k', 'b:old', 'b:new', 10 ) );
        $this->assertStringContainsString( "cache_value = 'b:new'", $wpdb->queries[0] );
        $this->assertStringContainsString( "cache_key = 'k' AND cache_value = 'b:old'", $wpdb->queries[0] );
    }

    public function test_trim_to_max_removes_oldest_keys() {
        list( $store, $wpdb ) = $this->store_with_fake();
        $wpdb->vars['var'] = '5';
        $wpdb->cols = array( 'a:1', 'a:2' );
        $removed = $store->trim_to_max( 3 );
        $this->assertSame( 2, $removed );
        $this->assertStringContainsString( 'LIMIT 2', $wpdb->queries[1] );
        $this->assertStringContainsString( "cache_key IN ('a:1', 'a:2')", $wpdb->queries[2] );
    }

    public function test_errors_are_ignored() {
        list( $store, $wpdb ) = $this->store_with_fake();
        $wpdb->return_false = true;
        $this->assertFalse( $store->upsert( 'k', 'g', 'b:x', 0, 0 ) );
        $this->assertFalse( $store->delete( 'k' ) );
        $this->assertFalse( $store->flush() );
        $this->assertNull( $store->fetch( 'k' ) );
        $this->assertSame( 0, $store->count() );
        $this->assertGreaterThan( 0, $store->errors );
    }
}
