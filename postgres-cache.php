<?php
/**
 * Plugin Name: Postgres Cache for WordPress
 * Plugin URI: https://github.com/wilsonify/postgres-cache-for-wordpress
 * Description: Persistent WordPress object cache stored in PostgreSQL through pg4wp (PostgreSQL for WordPress).
 * Version: 1.0.0
 * Requires PHP: 8.1
 * Author: Wilsonify
 * Author URI: https://github.com/wilsonify
 * License: MIT
 * License URI: https://opensource.org/licenses/MIT
 * Text Domain: pgcache
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

define( 'PGCACHE_VERSION', '1.0.0' );
define( 'PGCACHE_SCHEMA_VERSION', 1 );
define( 'PGCACHE_PLUGIN_FILE', __FILE__ );
define( 'PGCACHE_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'PGCACHE_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'PGCACHE_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

require_once PGCACHE_PLUGIN_DIR . 'includes/autoload.php';

register_activation_hook( __FILE__, array( 'PgCache\\Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'PgCache\\Plugin', 'deactivate' ) );

PgCache\Plugin::instance()->init();
