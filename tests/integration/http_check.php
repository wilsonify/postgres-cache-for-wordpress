<?php
/**
 * HTTP render checks for the integration harness. Requires Apache running
 * inside the integration container.
 */

$host = 'pgcache.test';
$urls = array(
    '/'             => array( 200, '' ),
    '/shop/'        => array( 200, 'PGCache Test Product' ),
    '/product/pgcache-test-product/' => array( 200, 'PGCache Test Product' ),
    '/cart/'        => array( 200, '' ),
    '/my-account/'  => array( 200, '' ),
    '/wp-login.php' => array( 200, '' ),
);

$passed = 0;
$failed = 0;
foreach ( $urls as $path => $expect ) {
    list( $status, $needle ) = $expect;
    $ch = curl_init( 'http://127.0.0.1' . $path );
    curl_setopt( $ch, CURLOPT_HTTPHEADER, array( 'Host: ' . $host ) );
    curl_setopt( $ch, CURLOPT_RETURNTRANSFER, true );
    curl_setopt( $ch, CURLOPT_FOLLOWLOCATION, false );
    curl_setopt( $ch, CURLOPT_TIMEOUT, 30 );
    $body   = curl_exec( $ch );
    $code   = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE );
    $error  = curl_error( $ch );
    curl_close( $ch );

    $ok = '' === $error && $code === $status;
    if ( $ok && '' !== $needle ) {
        $ok = false !== strpos( (string) $body, $needle );
    }
    if ( $ok ) {
        $bad = preg_match( '/Fatal error|Parse error|Warning:|Notice:|Deprecated:|pg4wp|there has been a critical error/i', (string) $body );
        if ( $bad ) {
            $ok = false;
        }
    }
    if ( $ok ) {
        $passed++;
        echo "PASS: HTTP {$code} {$path}\n";
    } else {
        $failed++;
        echo "FAIL: HTTP {$code} {$path} error={$error}\n";
    }
}

// Admin pages render for a logged-in administrator.
$admin_cookies = tempnam( sys_get_temp_dir(), 'pgcache-cookies' );
$ch = curl_init( 'http://127.0.0.1/wp-login.php' );
curl_setopt( $ch, CURLOPT_HTTPHEADER, array( 'Host: ' . $host ) );
curl_setopt( $ch, CURLOPT_POST, true );
curl_setopt( $ch, CURLOPT_POSTFIELDS, http_build_query( array(
    'log'         => 'admin',
    'pwd'         => 'password',
    'wp-submit'   => 'Log In',
    'redirect_to' => 'http://' . $host . '/wp-admin/',
    'testcookie'  => '1',
) ) );
curl_setopt( $ch, CURLOPT_COOKIEJAR, $admin_cookies );
curl_setopt( $ch, CURLOPT_COOKIEFILE, $admin_cookies );
curl_setopt( $ch, CURLOPT_RETURNTRANSFER, true );
curl_setopt( $ch, CURLOPT_TIMEOUT, 30 );
curl_exec( $ch );
$login_code = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE );
curl_close( $ch );

$admin_urls = array( '/wp-admin/', '/wp-admin/plugins.php', '/wp-admin/options-general.php', '/wp-admin/admin.php?page=wc-settings' );
foreach ( $admin_urls as $path ) {
    $ch = curl_init( 'http://127.0.0.1' . $path );
    curl_setopt( $ch, CURLOPT_HTTPHEADER, array( 'Host: ' . $host ) );
    curl_setopt( $ch, CURLOPT_COOKIEFILE, $admin_cookies );
    curl_setopt( $ch, CURLOPT_RETURNTRANSFER, true );
    curl_setopt( $ch, CURLOPT_FOLLOWLOCATION, true );
    curl_setopt( $ch, CURLOPT_TIMEOUT, 30 );
    $body = curl_exec( $ch );
    $code = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE );
    curl_close( $ch );
    $ok = ( 200 === $code || 302 === $code ) && ! preg_match( '/Fatal error|Parse error|Warning:|Notice:|Deprecated:|there has been a critical error/i', (string) $body );
    if ( $ok ) {
        $passed++;
        echo "PASS: admin HTTP {$code} {$path}\n";
    } else {
        $failed++;
        echo "FAIL: admin HTTP {$code} {$path}\n";
    }
}
@unlink( $admin_cookies );

// Cart add-to-cart flow with a browser cookie session.
$_SERVER['HTTP_HOST']             = $host;
$_SERVER['REQUEST_URI']           = '/';
$_SERVER['REQUEST_METHOD']        = 'GET';
require_once '/var/www/html/wp-load.php';
$product_post = get_page_by_path( 'pgcache-test-product', OBJECT, 'product' );
$product_id   = $product_post ? (int) $product_post->ID : 0;

$cart_cookies = tempnam( sys_get_temp_dir(), 'pgcache-cart-cookies' );
$ch = curl_init( 'http://127.0.0.1/product/pgcache-test-product/' );
curl_setopt( $ch, CURLOPT_HTTPHEADER, array( 'Host: ' . $host ) );
curl_setopt( $ch, CURLOPT_COOKIEJAR, $cart_cookies );
curl_setopt( $ch, CURLOPT_COOKIEFILE, $cart_cookies );
curl_setopt( $ch, CURLOPT_RETURNTRANSFER, true );
curl_setopt( $ch, CURLOPT_TIMEOUT, 30 );
curl_exec( $ch );
curl_close( $ch );

$ch = curl_init( 'http://127.0.0.1/?wc-ajax=add_to_cart' );
curl_setopt( $ch, CURLOPT_HTTPHEADER, array( 'Host: ' . $host ) );
curl_setopt( $ch, CURLOPT_POST, true );
curl_setopt( $ch, CURLOPT_POSTFIELDS, http_build_query( array( 'product_id' => $product_id, 'quantity' => 1 ) ) );
curl_setopt( $ch, CURLOPT_COOKIEJAR, $cart_cookies );
curl_setopt( $ch, CURLOPT_COOKIEFILE, $cart_cookies );
curl_setopt( $ch, CURLOPT_RETURNTRANSFER, true );
curl_setopt( $ch, CURLOPT_TIMEOUT, 30 );
$add_body = curl_exec( $ch );
$add_code = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE );
curl_close( $ch );
$add_ok = 200 === $add_code && $product_id > 0 && false !== strpos( (string) $add_body, '"fragments"' );

$ch = curl_init( 'http://127.0.0.1/cart/' );
curl_setopt( $ch, CURLOPT_HTTPHEADER, array( 'Host: ' . $host ) );
curl_setopt( $ch, CURLOPT_COOKIEFILE, $cart_cookies );
curl_setopt( $ch, CURLOPT_RETURNTRANSFER, true );
curl_setopt( $ch, CURLOPT_TIMEOUT, 30 );
$cart_body = curl_exec( $ch );
$cart_code = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE );
curl_close( $ch );
$cart_ok = 200 === $cart_code
    && ! preg_match( '/Fatal error|Parse error|Warning:|Notice:|Deprecated:|there has been a critical error/i', (string) $cart_body )
    && ( false !== strpos( (string) $cart_body, 'PGCache Test Product' ) || false !== strpos( (string) $cart_body, 'woocommerce' ) );

$ch = curl_init( 'http://127.0.0.1/checkout/' );
curl_setopt( $ch, CURLOPT_HTTPHEADER, array( 'Host: ' . $host ) );
curl_setopt( $ch, CURLOPT_COOKIEFILE, $cart_cookies );
curl_setopt( $ch, CURLOPT_RETURNTRANSFER, true );
curl_setopt( $ch, CURLOPT_TIMEOUT, 30 );
$checkout_body = curl_exec( $ch );
$checkout_code = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE );
curl_close( $ch );
$checkout_ok = 200 === $checkout_code
    && ! preg_match( '/Fatal error|Parse error|Warning:|Notice:|Deprecated:|there has been a critical error/i', (string) $checkout_body );

if ( $add_ok && $cart_ok && $checkout_ok ) {
    $passed++;
    echo "PASS: add to cart, cart and checkout flow
";
} else {
    $failed++;
    echo "FAIL: add to cart flow (ajax HTTP {$add_code}, cart HTTP {$cart_code}, checkout HTTP {$checkout_code})
";
}
@unlink( $cart_cookies );

echo "
HTTP render result: {$passed} passed, {$failed} failed
";
exit( $failed > 0 ? 1 : 0 );
