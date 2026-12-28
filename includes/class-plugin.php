<?php
/**
 * Plugin bootstrap: hooks, activation, cron cleanup, admin notice and WP-CLI.
 */

namespace PgCache;

if ( ! defined( 'ABSPATH' ) && ! defined( 'PGCACHE_CLI' ) ) {
    exit;
}

class Plugin {

    const CRON_HOOK     = 'pgcache_cleanup';
    const CRON_SCHEDULE = 'pgcache_cleanup_interval';

    /** @var self|null */
    private static $instance = null;

    public static function instance() {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public function init() {
        add_action( 'plugins_loaded', array( $this, 'maybe_upgrade' ) );
        add_action( 'plugins_loaded', array( $this, 'refresh_object_cache' ), 20 );
        add_action( 'plugins_loaded', array( $this, 'load_textdomain' ) );
        add_action( 'admin_notices', array( $this, 'admin_notices' ) );
        add_filter( 'cron_schedules', array( $this, 'cron_schedules' ) );
        add_action( self::CRON_HOOK, array( $this, 'run_cleanup' ) );

        if ( defined( 'WP_CLI' ) && WP_CLI ) {
            \WP_CLI::add_command( 'pgcache', CliCommand::class );
        }
    }

    public function load_textdomain() {
        load_plugin_textdomain( 'pgcache', false, dirname( PGCACHE_PLUGIN_BASENAME ) . '/languages' );
    }

    /**
     * Create or upgrade the table only when the stored schema version differs.
     */
    public function maybe_upgrade() {
        if ( ! Dependency::is_pg4wp_available() ) {
            return;
        }
        $config  = new Config();
        $current = function_exists( 'get_option' ) ? (int) get_option( Installer::schema_option(), 0 ) : 0;
        if ( $current !== $config->schema_version() ) {
            Installer::install_schema( null, $config );
        }
        // Activation may be skipped when active_plugins is applied from
        // settings as code, so make sure the drop-in and cron event exist.
        if ( defined( 'WP_CONTENT_DIR' ) && ! file_exists( WP_CONTENT_DIR . '/object-cache.php' ) ) {
            Installer::install_dropin();
        }
        if ( function_exists( 'wp_next_scheduled' ) && ! wp_next_scheduled( self::CRON_HOOK ) ) {
            wp_schedule_event( time() + 60, self::CRON_SCHEDULE, self::CRON_HOOK );
        }
    }

    /**
     * Apply settings that plugins added through filters after the cache was
     * created at wp_start_object_cache().
     */
    public function refresh_object_cache() {
        global $wp_object_cache;
        if ( is_object( $wp_object_cache ) && method_exists( $wp_object_cache, 'refresh_config' ) ) {
            $wp_object_cache->refresh_config();
        }
    }

    public function admin_notices() {
        if ( Dependency::is_pg4wp_available() ) {
            return;
        }
        if ( function_exists( 'current_user_can' ) && ! current_user_can( 'manage_options' ) ) {
            return;
        }
        echo '<div class="notice notice-error"><p>' . esc_html( Dependency::missing_message() ) . '</p></div>';
    }

    public function cron_schedules( $schedules ) {
        $config = new Config();
        $schedules[ self::CRON_SCHEDULE ] = array(
            'interval' => $config->cleanup_interval(),
            'display'  => __( 'Postgres Cache cleanup', 'pgcache' ),
        );
        return $schedules;
    }

    public function run_cleanup() {
        global $wp_object_cache;
        if ( is_object( $wp_object_cache ) && method_exists( $wp_object_cache, 'cleanup' ) ) {
            $wp_object_cache->cleanup();
            return;
        }
        if ( ! Dependency::is_pg4wp_available() ) {
            return;
        }
        global $wpdb;
        $store = new Store( $wpdb, new Config() );
        $store->delete_expired( time() );
        $store->trim_to_max( ( new Config() )->max_rows() );
    }

    public static function activate() {
        $config = new Config();
        if ( Dependency::is_pg4wp_available() ) {
            Installer::install_schema( null, $config );
        }
        Installer::install_dropin();

        if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
            add_filter( 'cron_schedules', array( self::instance(), 'cron_schedules' ) );
            wp_schedule_event( time() + 60, self::CRON_SCHEDULE, self::CRON_HOOK );
        }
    }

    public static function deactivate() {
        wp_clear_scheduled_hook( self::CRON_HOOK );
        Installer::remove_dropin();
    }
}
