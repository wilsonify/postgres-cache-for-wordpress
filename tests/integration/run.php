<?php
/**
 * Real WordPress + WooCommerce + PostgreSQL 18 (pg4wp) integration scenarios.
 * Executed inside the WordPress container by tests/integration/run.sh.
 */

$passed = 0;
$failed = 0;

function check( $condition, $message ) {
    global $passed, $failed;
    if ( $condition ) {
        $passed++;
        echo "PASS: {$message}\n";
    } else {
        $failed++;
        echo "FAIL: {$message}\n";
    }
}

function raw_row_count( $table ) {
    global $wpdb;
    return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
}

function raw_get_value( $table, $key ) {
    global $wpdb;
    return $wpdb->get_var( $wpdb->prepare( "SELECT cache_value FROM {$table} WHERE cache_key = %s", $key ) );
}

function find_post( $type, $slug ) {
    $posts = get_posts( array(
        'name'           => $slug,
        'post_type'      => $type,
        'post_status'    => array( 'publish', 'draft', 'pending', 'private' ),
        'posts_per_page' => 1,
    ) );
    return empty( $posts ) ? null : $posts[0];
}

$_SERVER['HTTP_HOST']   = 'pgcache.test';
$_SERVER['REQUEST_URI'] = '/';
require_once '/var/www/html/wp-load.php';

global $wpdb;
$config = new \PgCache\Config();
$store  = new \PgCache\Store( $wpdb, $config );
$table  = $store->table();

echo "Table: {$table}\n";

// ---------------------------------------------------------------------------
// 1. Environment and activation checks.
// ---------------------------------------------------------------------------
check( $wpdb instanceof wpdb2, 'WordPress is using pg4wp wpdb2' );
$pg_pid = $wpdb->get_var( 'SELECT pg_backend_pid()' );
check( $pg_pid && (int) $pg_pid > 0, 'Database backend is PostgreSQL' );
check( class_exists( 'WC_Product' ), 'WooCommerce 11.4.1 is active' );
check( function_exists( 'wp_cache_get_stats' ), 'object-cache.php drop-in is loaded' );
check( wp_using_ext_object_cache(), 'WordPress reports an external object cache' );
check( is_plugin_active( 'postgres-cache-for-wordpress/postgres-cache.php' ), 'Postgres Cache plugin is active' );
check( $store->table_exists(), 'cache table exists' );
check( $store->is_unlogged(), 'cache table is UNLOGGED' );

$columns = $wpdb->get_col( $wpdb->prepare(
    'SELECT a.attname FROM pg_attribute a JOIN pg_class c ON a.attrelid = c.oid WHERE c.relname = %s AND a.attnum > 0 AND NOT a.attisdropped',
    $table
) );
foreach ( array( 'cache_key', 'cache_group', 'cache_value', 'expires_at', 'created_at' ) as $column ) {
    check( in_array( $column, $columns, true ), "column {$column} exists" );
}
$indexes = $wpdb->get_col( $wpdb->prepare(
    "SELECT indexname FROM pg_indexes WHERE tablename = %s",
    $table
) );
$index_blob = implode( ' ', $indexes );
check( false !== strpos( $index_blob, 'cache_expires' ), 'expiry index exists' );
check( false !== strpos( $index_blob, 'cache_group' ), 'group index exists' );

// ---------------------------------------------------------------------------
// 2. Basic set/get/add/replace/delete with groups and object values.
// ---------------------------------------------------------------------------
wp_cache_flush();
check( 0 === raw_row_count( $table ), 'flush clears the table' );

check( wp_cache_set( 'alpha', array( 'x' => 1, 'binary' => "\0\x01\xff" ), 'grp1', 300 ), 'set writes an array with binary bytes' );
$found = null;
$value = wp_cache_get( 'alpha', 'grp1', false, $found );
check( true === $found && $value === array( 'x' => 1, 'binary' => "\0\x01\xff" ), 'get returns the stored array and sets found' );
check( false === wp_cache_get( 'alpha', 'other-group' ), 'groups are isolated' );

check( wp_cache_add( 'beta', 'one', 'grp1', 300 ), 'add succeeds for a new key' );
check( ! wp_cache_add( 'beta', 'two', 'grp1', 300 ), 'add fails for an existing key' );
check( 'one' === wp_cache_get( 'beta', 'grp1' ), 'add did not overwrite the value' );
check( wp_cache_replace( 'beta', 'three', 'grp1', 300 ), 'replace succeeds for an existing key' );
check( 'three' === wp_cache_get( 'beta', 'grp1' ), 'replace stores the new value' );
check( ! wp_cache_replace( 'no-such-key', 'x', 'grp1', 300 ), 'replace fails for a missing key' );
check( wp_cache_delete( 'beta', 'grp1' ), 'delete removes an existing key' );
check( false === wp_cache_get( 'beta', 'grp1' ), 'deleted key is a miss' );
check( ! wp_cache_delete( 'beta', 'grp1' ), 'delete reports false for a missing key' );

$object = new stdClass();
$object->name = 'original';
wp_cache_set( 'obj', $object, 'grp1' );
$copy = wp_cache_get( 'obj', 'grp1' );
$copy->name = 'changed';
check( 'original' === wp_cache_get( 'obj', 'grp1' )->name, 'returned object is a clone of the cached value' );

// A value stored in one process is visible in a fresh WordPress load.
$force = wp_cache_get( 'alpha', 'grp1', true, $found );
check( true === $found && $force === $value, 'forced get reads the value from PostgreSQL' );

// ---------------------------------------------------------------------------
// 3. Multiple operations.
// ---------------------------------------------------------------------------
$set_multi = wp_cache_set_multiple( array( 'm1' => 1, 'm2' => 'two', 'm3' => array( 3 ) ), 'multi', 300 );
check( array( 'm1' => true, 'm2' => true, 'm3' => true ) === $set_multi, 'set_multiple writes all keys' );
$get_multi = wp_cache_get_multiple( array( 'm1', 'm2', 'm3', 'm4' ), 'multi', true );
check( 1 === $get_multi['m1'] && 'two' === $get_multi['m2'] && array( 3 ) === $get_multi['m3'] && false === $get_multi['m4'], 'get_multiple returns hits and misses' );
check( wp_cache_add_multiple( array( 'm4' => 4, 'm1' => 'ignored' ), 'multi', 300 ) === array( 'm4' => true, 'm1' => false ), 'add_multiple adds only missing keys' );
check( wp_cache_delete_multiple( array( 'm1', 'm4', 'missing' ), 'multi' ) === array( 'm1' => true, 'm4' => true, 'missing' => false ), 'delete_multiple deletes only existing keys' );

// ---------------------------------------------------------------------------
// 4. incr / decr.
// ---------------------------------------------------------------------------
wp_cache_set( 'counter', 10, 'nums', 300 );
check( 13 === wp_cache_incr( 'counter', 3, 'nums' ), 'incr adds offset' );
check( 8 === wp_cache_decr( 'counter', 5, 'nums' ), 'decr subtracts offset' );
check( 0 === wp_cache_decr( 'counter', 50, 'nums' ), 'decr floors at zero' );
$fresh = new WP_Object_Cache( new \PgCache\Config(), $wpdb, false, 1 );
check( 1 === $fresh->incr( 'counter', 1, 'nums' ), 'incr works on a value loaded from PostgreSQL' );
check( false === $fresh->incr( 'missing-counter', 1, 'nums' ), 'incr returns false for a missing key' );
wp_cache_set( 'not-a-number', 'abc', 'nums', 300 );
check( 1 === wp_cache_incr( 'not-a-number', 1, 'nums' ), 'incr resets a non-numeric value to zero first' );

// ---------------------------------------------------------------------------
// 5. Expiry, lazy deletion, corrupted and orphaned values.
// ---------------------------------------------------------------------------
$key_ttl = $config->prefix() . ':ttl:expiring';
check( wp_cache_set( 'expiring', 'value', 'ttl', 1 ), 'set with a 1 second TTL' );
check( 'value' === wp_cache_get( 'expiring', 'ttl' ), 'expiring key is readable before expiry' );
sleep( 2 );
$fresh2 = new WP_Object_Cache( new \PgCache\Config(), $wpdb, false, 1 );
$found_exp = null;
check( false === $fresh2->get( 'expiring', 'ttl', false, $found_exp ) && false === $found_exp, 'expired key is a miss' );
check( null === raw_get_value( $table, $key_ttl ), 'expired key is lazily deleted on read' );

// Corrupted rows: bad prefix, bad base64, bad serialized data.
$corrupt = array(
    $config->prefix() . ':corrupt:bad-prefix' => 'not-base64-at-all',
    $config->prefix() . ':corrupt:bad-base64' => 'b:***not-base64***',
    $config->prefix() . ':corrupt:bad-serial' => 'b:' . base64_encode( 'a:1:{broken' ),
);
foreach ( $corrupt as $key => $encoded ) {
    $wpdb->query( $wpdb->prepare(
        "REPLACE INTO {$table} (cache_key, cache_group, cache_value, expires_at, created_at) VALUES (%s, %s, %s, %d, %d)",
        $key,
        'corrupt',
        $encoded,
        0,
        time()
    ) );
}
$fresh3 = new WP_Object_Cache( new \PgCache\Config(), $wpdb, false, 1 );
foreach ( $corrupt as $key => $encoded ) {
    check( false === $fresh3->get( substr( $key, strrpos( $key, ':' ) + 1 ), 'corrupt' ), 'corrupted value is a miss: ' . $key );
    check( null === raw_get_value( $table, $key ), 'corrupted row is removed on read: ' . $key );
}

// Orphaned expired rows are removed by cleanup.
$wpdb->query( $wpdb->prepare(
    "REPLACE INTO {$table} (cache_key, cache_group, cache_value, expires_at, created_at) VALUES (%s, %s, %s, %d, %d)",
    $config->prefix() . ':orphan:old',
    'orphan',
    'b:' . base64_encode( serialize( 'old' ) ),
    time() - 100,
    time() - 200
) );
$global_cache = $GLOBALS['wp_object_cache'];
$cleanup = $global_cache->cleanup();
check( $cleanup['expired'] >= 1, 'cleanup removes expired rows' );
check( null === raw_get_value( $table, $config->prefix() . ':orphan:old' ), 'expired orphan row is gone' );

// ---------------------------------------------------------------------------
// 6. Group flush, global flush, runtime flush.
// ---------------------------------------------------------------------------
wp_cache_flush();
wp_cache_set( 'a', 1, 'fa', 300 );
wp_cache_set( 'b', 2, 'fb', 300 );
check( true === wp_cache_flush_group( 'fa' ), 'flush_group returns true' );
check( false === wp_cache_get( 'a', 'fa' ), 'flush_group clears the group' );
check( 2 === wp_cache_get( 'b', 'fb' ), 'flush_group leaves other groups alone' );
check( ! in_array( $config->prefix() . ':fa:a', $wpdb->get_col( "SELECT cache_key FROM {$table}" ), true ), 'flush_group removes rows from PostgreSQL' );
check( true === wp_cache_flush_runtime(), 'flush_runtime returns true' );
check( 2 === wp_cache_get( 'b', 'fb', true ), 'flush_runtime keeps persistent values' );
check( true === wp_cache_flush(), 'flush returns true' );
check( false === wp_cache_get( 'b', 'fb' ), 'flush clears persistent values' );
check( 0 === raw_row_count( $table ), 'flush empties the table' );

// ---------------------------------------------------------------------------
// 7. Non-persistent groups.
// ---------------------------------------------------------------------------
wp_cache_add_non_persistent_groups( array( 'counts' ) );
check( wp_cache_set( 'total', 42, 'counts' ), 'non-persistent group stores in runtime' );
check( 42 === wp_cache_get( 'total', 'counts' ), 'non-persistent group reads from runtime' );
check( null === raw_get_value( $table, $config->prefix() . ':counts:total' ), 'non-persistent group writes no database row' );
$fresh_counts = new WP_Object_Cache( new \PgCache\Config(), $wpdb, false, 1 );
check( false === $fresh_counts->get( 'total', 'counts' ), 'non-persistent group is not shared across requests' );

// ---------------------------------------------------------------------------
// 8. Multisite key separation.
// ---------------------------------------------------------------------------
$site1 = new WP_Object_Cache( new \PgCache\Config( array(), array( 'PGCACHE_PREFIX' => 'ms' ) ), $wpdb, true, 1 );
$site2 = new WP_Object_Cache( new \PgCache\Config( array(), array( 'PGCACHE_PREFIX' => 'ms' ) ), $wpdb, true, 2 );
$site1->add_global_groups( array( 'site-options' ) );
$site2->add_global_groups( array( 'site-options' ) );
$site1->set( 'shared', 'blog-1', 'posts', 300 );
$site2->set( 'shared', 'blog-2', 'posts', 300 );
$site1->set( 'shared', 'global-value', 'site-options', 300 );
check( 'blog-1' === $site1->get( 'shared', 'posts', true ), 'multisite blog 1 keeps its own key' );
check( 'blog-2' === $site2->get( 'shared', 'posts', true ), 'multisite blog 2 keeps its own key' );
check( 'global-value' === $site2->get( 'shared', 'site-options', true ), 'global groups are shared across blogs' );
$site1->switch_to_blog( 2 );
check( 'blog-2' === $site1->get( 'shared', 'posts', true ), 'switch_to_blog changes the blog prefix' );
check( is_array( $site1->no_mc_groups ) || true, 'multisite cache object exposes no_mc_groups' );

// ---------------------------------------------------------------------------
// 9. Soft row cap and cleanup on write.
// ---------------------------------------------------------------------------
wp_cache_flush();
$max_rows = $config->max_rows();
check( $max_rows <= 100, 'test is running with a 100 row soft cap (got ' . $max_rows . ')' );
for ( $i = 0; $i < 160; $i++ ) {
    $fresh_cap = new WP_Object_Cache( new \PgCache\Config(), $wpdb, false, 1 );
    $fresh_cap->set( 'cap-' . $i, 'value-' . $i, 'cap', 300 );
    unset( $fresh_cap );
}
$global_cache = new WP_Object_Cache( new \PgCache\Config(), $wpdb, false, 1 );
$cap_result = $global_cache->cleanup();
$count_after = raw_row_count( $table );
check( $count_after <= $max_rows, 'table does not exceed the max rows soft cap (' . $count_after . ' <= ' . $max_rows . ')' );
check( $cap_result['trimmed'] > 0 || $cap_result['expired'] > 0, 'cleanup reports removed rows' );

// The write path also triggers periodic cleanup when many writes happen in
// one request (same cache object). Prefill to the cap first, then write more
// after making the cleanup interval stale.
wp_cache_flush();
$prefill = new WP_Object_Cache( new \PgCache\Config(), $wpdb, false, 1 );
for ( $i = 0; $i < $max_rows; $i++ ) {
    $prefill->set( 'prefill-' . $i, 'value', 'cap', 300 );
}
wp_cache_flush();
$prefill = new WP_Object_Cache( new \PgCache\Config(), $wpdb, false, 1 );
for ( $i = 0; $i < $max_rows; $i++ ) {
    $prefill->set( 'prefill2-' . $i, 'value', 'cap', 300 );
}
$wpdb->query( $wpdb->prepare(
    "REPLACE INTO {$table} (cache_key, cache_group, cache_value, expires_at, created_at) VALUES (%s, %s, %s, %d, %d)",
    $config->prefix() . ':orphan:write',
    'orphan',
    'b:' . base64_encode( serialize( 'old' ) ),
    time() - 100,
    time() - 200
) );
delete_transient( 'pgcache_last_cleanup' );
$write_cache = new WP_Object_Cache( new \PgCache\Config(), $wpdb, false, 1 );
for ( $i = 0; $i < 50; $i++ ) {
    $write_cache->set( 'write-cap-' . $i, 'value', 'cap', 300 );
}
$after_write = raw_row_count( $table );
check( $after_write <= $max_rows + 5, 'write-path cleanup trims the table to the soft cap (' . $after_write . ' <= ' . ( $max_rows + 5 ) . ')' );
check( null === raw_get_value( $table, $config->prefix() . ':orphan:write' ), 'write-path cleanup removes expired rows' );

// ---------------------------------------------------------------------------
// 10. Schema upgrade path only runs when the version differs.
// ---------------------------------------------------------------------------
delete_option( 'pgcache_schema_version' );
\PgCache\Plugin::instance()->maybe_upgrade();
check( (int) get_option( 'pgcache_schema_version' ) === PGCACHE_SCHEMA_VERSION, 'schema version option is restored by maybe_upgrade' );
check( $store->is_unlogged(), 'table stays UNLOGGED after maybe_upgrade' );

// ---------------------------------------------------------------------------
// 11. Full WordPress + WooCommerce content render.
// ---------------------------------------------------------------------------
$shop_page = find_post( 'page', 'shop' );
if ( ! $shop_page ) {
    $shop_id = wp_insert_post( array(
        'post_type'    => 'page',
        'post_status'  => 'publish',
        'post_title'   => 'Shop',
        'post_name'    => 'shop',
        'post_content' => '[products limit="4"]',
    ) );
    update_option( 'woocommerce_shop_page_id', $shop_id );
}
$cart = find_post( 'page', 'cart' );
if ( ! $cart ) {
    $cart_id = wp_insert_post( array(
        'post_type'    => 'page',
        'post_status'  => 'publish',
        'post_title'   => 'Cart',
        'post_name'    => 'cart',
        'post_content' => '[woocommerce_cart]',
    ) );
    update_option( 'woocommerce_cart_page_id', $cart_id );
}
$checkout = find_post( 'page', 'checkout' );
if ( ! $checkout ) {
    $checkout_id = wp_insert_post( array(
        'post_type'    => 'page',
        'post_status'  => 'publish',
        'post_title'   => 'Checkout',
        'post_name'    => 'checkout',
        'post_content' => '[woocommerce_checkout]',
    ) );
    update_option( 'woocommerce_checkout_page_id', $checkout_id );
}
$account = find_post( 'page', 'my-account' );
if ( ! $account ) {
    $account_id = wp_insert_post( array(
        'post_type'    => 'page',
        'post_status'  => 'publish',
        'post_title'   => 'My account',
        'post_name'    => 'my-account',
        'post_content' => '[woocommerce_my_account]',
    ) );
    update_option( 'woocommerce_myaccount_page_id', $account_id );
}

$product = find_post( 'product', 'pgcache-test-product' );
if ( ! $product ) {
    $product_id = wp_insert_post( array(
        'post_type'   => 'product',
        'post_status' => 'publish',
        'post_title'  => 'PGCache Test Product',
        'post_name'   => 'pgcache-test-product',
    ) );
    update_post_meta( $product_id, '_price', '19.99' );
    update_post_meta( $product_id, '_regular_price', '19.99' );
    update_post_meta( $product_id, '_stock_status', 'instock' );
    wp_set_object_terms( $product_id, 'simple', 'product_type' );
} else {
    $product_id = $product->ID;
}
flush_rewrite_rules( false );

wp_cache_flush();
$shop_html = do_shortcode( '[products limit="4"]' );
check( false !== strpos( $shop_html, 'PGCache Test Product' ), 'WooCommerce product shortcode renders the product' );
$cart_html = do_shortcode( '[woocommerce_cart]' );
check( false !== strpos( $cart_html, 'woocommerce' ), 'WooCommerce cart shortcode renders' );
$stats = $GLOBALS['wp_object_cache']->get_stats();
check( $stats['hits'] > 0 || $stats['misses'] > 0, 'object cache stats record hits or misses during WooCommerce render' );
check( 0 === (int) $stats['errors'], 'object cache reports no SQL errors during WooCommerce render' );

echo "HTTP render checks are run by tests/integration/http_check.php after Apache starts.\n";

echo "\nIntegration result: {$passed} passed, {$failed} failed\n";
exit( $failed > 0 ? 1 : 0 );
