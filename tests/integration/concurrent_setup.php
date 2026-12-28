<?php
$_SERVER['HTTP_HOST']             = 'pgcache.test';
$_SERVER['REQUEST_URI']           = '/';
$_SERVER['REQUEST_METHOD']        = 'GET';
require_once '/var/www/html/wp-load.php';

wp_cache_flush();
$ok_counter = wp_cache_set( 'shared_counter', 0, 'pgcache_concurrency', 300 );
$ok_key     = wp_cache_set( 'shared_key', 'initial', 'pgcache_concurrency', 300 );
echo ( $ok_counter && $ok_key ) ? "PASS: concurrency keys initialized\n" : "FAIL: could not initialize concurrency keys\n";
exit( $ok_counter && $ok_key ? 0 : 1 );
