<?php
$_SERVER['HTTP_HOST']      = 'pgcache.test';
$_SERVER['REQUEST_URI']    = '/';
$_SERVER['REQUEST_METHOD'] = 'GET';
require_once '/var/www/html/wp-load.php';

$pid = getmypid();
for ( $i = 0; $i < 200; $i++ ) {
    $result = wp_cache_incr( 'shared_counter', 1, 'pgcache_concurrency' );
    if ( false === $result ) {
        fwrite( STDERR, "incr failed in worker {$pid}\n" );
        exit( 1 );
    }
    $set_result = wp_cache_set( 'shared_key', "writer-{$pid}-{$i}", 'pgcache_concurrency', 300 );
    $get_value  = wp_cache_get( 'shared_key', 'pgcache_concurrency', true );
    if ( false === $set_result || false === $get_value ) {
        fwrite( STDERR, "set/get failed in worker {$pid}\n" );
        exit( 1 );
    }
}
