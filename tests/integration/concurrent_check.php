<?php
$_SERVER['HTTP_HOST']      = 'pgcache.test';
$_SERVER['REQUEST_URI']    = '/';
$_SERVER['REQUEST_METHOD'] = 'GET';
require_once '/var/www/html/wp-load.php';

$counter = wp_cache_get( 'shared_counter', 'pgcache_concurrency', true );
$key     = wp_cache_get( 'shared_key', 'pgcache_concurrency', true );
$expected = 8 * 200;
$ok = ( (int) $counter === $expected ) && is_string( $key ) && 0 === strpos( $key, 'writer-' );
echo 'Counter value: ' . var_export( $counter, true ) . " (expected {$expected})\n";
echo 'Shared key value: ' . var_export( $key, true ) . "\n";
echo $ok ? "PASS: parallel incr/set writers lost no updates\n" : "FAIL: parallel writers lost updates or failed\n";
exit( $ok ? 0 : 1 );
