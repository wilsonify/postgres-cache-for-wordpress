<?php

use PHPUnit\Framework\TestCase;
use PgCache\Config;

class ObjectCacheTest extends TestCase {

    protected function tearDown(): void {
        $GLOBALS['pgcache_multisite'] = false;
        $GLOBALS['pgcache_blog_id'] = 1;
        $GLOBALS['pgcache_doing_it_wrong'] = array();
    }

    private function runtime_cache( $options = array(), $multisite = false, $blog_id = 1 ) {
        $options = array_merge( array( 'enabled' => true, 'persistent' => false ), $options );
        $config  = new Config( $options, array() );
        return new WP_Object_Cache( $config, new FakeWpdb(), $multisite, $blog_id );
    }

    public function test_set_get_delete() {
        $cache = $this->runtime_cache();
        $this->assertTrue( $cache->set( 'a', array( 'x' => 1 ), 'grp' ) );
        $this->assertTrue( $cache->get( 'a', 'grp' ) === array( 'x' => 1 ) );
        $this->assertTrue( $cache->delete( 'a', 'grp' ) );
        $this->assertFalse( $cache->get( 'a', 'grp' ) );
    }

    public function test_get_found_flag_and_stats() {
        $cache = $this->runtime_cache();
        $found = null;
        $cache->get( 'missing', 'grp', false, $found );
        $this->assertFalse( $found );
        $cache->set( 'present', false, 'grp' );
        $found = null;
        $value = $cache->get( 'present', 'grp', false, $found );
        $this->assertTrue( $found );
        $this->assertFalse( $value );
        $stats = $cache->get_stats();
        $this->assertSame( 1, $stats['hits'] );
        $this->assertSame( 1, $stats['misses'] );
        $this->assertSame( 0.5, $stats['hit_rate'] );
        $this->assertFalse( $stats['persistent'] );
    }

    public function test_add_replace_semantics() {
        $cache = $this->runtime_cache();
        $this->assertTrue( $cache->add( 'k', 'one', 'g' ) );
        $this->assertFalse( $cache->add( 'k', 'two', 'g' ) );
        $this->assertSame( 'one', $cache->get( 'k', 'g' ) );
        $this->assertTrue( $cache->replace( 'k', 'three', 'g' ) );
        $this->assertSame( 'three', $cache->get( 'k', 'g' ) );
        $this->assertFalse( $cache->replace( 'missing', 'x', 'g' ) );
    }

    public function test_multiple_operations() {
        $cache = $this->runtime_cache();
        $result = $cache->set_multiple( array( 'a' => 1, 'b' => 2 ), 'g' );
        $this->assertSame( array( 'a' => true, 'b' => true ), $result );
        $this->assertSame( array( 'a' => 1, 'b' => 2, 'c' => false ), $cache->get_multiple( array( 'a', 'b', 'c' ), 'g' ) );
        $this->assertSame( array( 'c' => true ), $cache->add_multiple( array( 'c' => 3 ), 'g' ) );
        $this->assertSame( array( 'a' => true, 'c' => true ), $cache->delete_multiple( array( 'a', 'c' ), 'g' ) );
        $this->assertFalse( $cache->get( 'a', 'g' ) );
    }

    public function test_incr_decr() {
        $cache = $this->runtime_cache();
        $this->assertFalse( $cache->incr( 'counter', 1, 'g' ) );
        $cache->set( 'counter', 5, 'g' );
        $this->assertSame( 7, $cache->incr( 'counter', 2, 'g' ) );
        $this->assertSame( 3, $cache->decr( 'counter', 4, 'g' ) );
        $this->assertSame( 0, $cache->decr( 'counter', 10, 'g' ) );
        $cache->set( 'text', 'abc', 'g' );
        $this->assertSame( 1, $cache->incr( 'text', 1, 'g' ) );
    }

    public function test_flush_and_flush_group() {
        $cache = $this->runtime_cache();
        $cache->set( 'a', 1, 'g1' );
        $cache->set( 'b', 2, 'g2' );
        $cache->flush_group( 'g1' );
        $this->assertFalse( $cache->get( 'a', 'g1' ) );
        $this->assertSame( 2, $cache->get( 'b', 'g2' ) );
        $cache->flush();
        $this->assertFalse( $cache->get( 'b', 'g2' ) );
    }

    public function test_flush_runtime_only() {
        $cache = $this->runtime_cache();
        $cache->set( 'a', 1, 'g' );
        $this->assertTrue( $cache->flush_runtime() );
        $this->assertFalse( $cache->get( 'a', 'g' ) );
    }

    public function test_non_persistent_groups() {
        $cache = $this->runtime_cache( array( 'persistent' => true ) );
        $cache->add_non_persistent_groups( array( 'counts' ) );
        $this->assertArrayHasKey( 'counts', $cache->no_mc_groups );
        $this->assertTrue( $cache->set( 'n', 5, 'counts' ) );
        $this->assertSame( 5, $cache->get( 'n', 'counts' ) );
        $this->assertTrue( $cache->flush_group( 'counts' ) );
        $this->assertFalse( $cache->get( 'n', 'counts' ) );
    }

    public function test_invalid_key_is_rejected() {
        $cache = $this->runtime_cache();
        $this->assertFalse( $cache->set( '', 1, 'g' ) );
        $this->assertFalse( $cache->get( array(), 'g' ) );
        $this->assertNotEmpty( $GLOBALS['pgcache_doing_it_wrong'] );
    }

    public function test_object_values_are_cloned_on_get() {
        $cache   = $this->runtime_cache();
        $object  = new stdClass();
        $object->value = 1;
        $cache->set( 'obj', $object, 'g' );
        $first = $cache->get( 'obj', 'g' );
        $first->value = 99;
        $second = $cache->get( 'obj', 'g' );
        $this->assertSame( 1, $second->value );
    }

    public function test_multisite_separates_blogs_and_keeps_global_groups() {
        $GLOBALS['pgcache_multisite'] = true;
        $cache = $this->runtime_cache( array(), true, 1 );
        $cache->add_global_groups( array( 'site-options' ) );
        $cache->set( 'shared', 'blog1', 'posts' );
        $cache->set( 'shared', 'global', 'site-options' );
        $cache->switch_to_blog( 2 );
        $this->assertFalse( $cache->get( 'shared', 'posts' ) );
        $this->assertSame( 'global', $cache->get( 'shared', 'site-options' ) );
        $cache->set( 'shared', 'blog2', 'posts' );
        $this->assertSame( 'blog2', $cache->get( 'shared', 'posts' ) );
        // Namespaced persistent keys include the blog id for non-global groups.
        $method = new ReflectionMethod( WP_Object_Cache::class, 'build_key' );
        $method->setAccessible( true );
        $cache->switch_to_blog( 1 );
        $key_blog_1 = $method->invoke( $cache, 'shared', 'posts' );
        $cache->switch_to_blog( 2 );
        $key_blog_2 = $method->invoke( $cache, 'shared', 'posts' );
        $this->assertNotSame( $key_blog_1, $key_blog_2 );
        $this->assertStringContainsString( '1:shared', $key_blog_1 );
        $this->assertStringContainsString( '2:shared', $key_blog_2 );
        $global_1 = $method->invoke( $cache, 'shared', 'site-options' );
        $cache->switch_to_blog( 1 );
        $global_2 = $method->invoke( $cache, 'shared', 'site-options' );
        $this->assertSame( $global_1, $global_2 );
    }

    public function test_database_error_is_a_miss_and_does_not_throw() {
        $config = new Config( array( 'enabled' => true, 'persistent' => true ), array() );
        $wpdb   = new FakeWpdb();
        $wpdb->return_false = true;
        $cache = new WP_Object_Cache( $config, $wpdb, false, 1 );
        $found = null;
        $this->assertFalse( $cache->get( 'k', 'g', false, $found ) );
        $this->assertFalse( $found );
        $this->assertFalse( $cache->set( 'k', 'v', 'g' ) );
        $this->assertFalse( $cache->delete( 'k', 'g' ) );
    }

    public function test_disabled_cache_stores_nothing() {
        $config = new Config( array( 'enabled' => false ), array() );
        $cache  = new WP_Object_Cache( $config, new FakeWpdb(), false, 1 );
        $this->assertFalse( $cache->set( 'a', 1, 'g' ) );
        $this->assertFalse( $cache->get( 'a', 'g' ) );
    }

    public function test_long_keys_are_hashed() {
        $cache = $this->runtime_cache();
        $key   = str_repeat( 'x', 300 );
        $this->assertTrue( $cache->set( $key, 'value', 'g' ) );
        $this->assertSame( 'value', $cache->get( $key, 'g' ) );
    }

    public function test_supports_flags() {
        $cache = $this->runtime_cache();
        foreach ( array( 'add_multiple', 'set_multiple', 'get_multiple', 'delete_multiple', 'flush_runtime', 'flush_group' ) as $feature ) {
            $this->assertTrue( $cache->supports( $feature ) );
        }
        $this->assertFalse( $cache->supports( 'unknown' ) );
    }

    public function test_wrapper_functions_delegate() {
        $GLOBALS['wp_object_cache'] = $this->runtime_cache();
        $this->assertTrue( wp_cache_set( 'fn', 'value', 'g' ) );
        $found = null;
        $this->assertSame( 'value', wp_cache_get( 'fn', 'g', false, $found ) );
        $this->assertTrue( $found );
        wp_cache_set( 'num', 1, 'g' );
        $this->assertSame( 2, wp_cache_incr( 'num', 1, 'g' ) );
        wp_cache_add_non_persistent_groups( array( 'counts' ) );
        $this->assertTrue( wp_cache_supports( 'flush_group' ) );
        $this->assertTrue( wp_cache_flush_group( 'g' ) );
        $this->assertFalse( wp_cache_get( 'fn', 'g' ) );
        $this->assertArrayHasKey( 'hits', wp_cache_get_stats() );
    }
}
