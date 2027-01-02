<?php
/**
 * Main NitroSpark class.
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class NitroSpark
 */
final class NitroSpark {

	private static ?NitroSpark $instance = null;

	public static function instance(): static {
		if ( null === static::$instance ) {
			static::$instance = new static();
		}
		return static::$instance;
	}

	private function __construct() {
		$this->load_dependencies();
		$this->register_hooks();
	}

	private function load_dependencies(): void {
		// Composer autoload (loads vite-for-wp PHP helper + PSR-4 classes).
		$autoload = NITROSPARK_PLUGIN_DIR . 'vendor/autoload.php';
		if ( file_exists( $autoload ) ) {
			require_once $autoload;
		}

		// NitroSpark app URL: config default, overridable in wp-config.php.
		$config = require NITROSPARK_PLUGIN_DIR . 'config/plugin.php';
		define( 'NITROSPARK_ROUTE_PREFIX', 'nitrospark/v1' );
		if ( ! defined( 'NITROSPARK_APP_URL' ) ) {
			define( 'NITROSPARK_APP_URL', untrailingslashit( $config['nitrospark_url'] ) );
		}
		// Receives visitor events (Insights\Sender).
		if ( ! defined( 'NITROSPARK_API_URL' ) ) {
			define( 'NITROSPARK_API_URL', untrailingslashit( $config['nitrospark_api_url'] ) );
		}
	}

	private function register_hooks(): void {
		register_activation_hook( NITROSPARK_PLUGIN_FILE, [ $this, 'activate' ] );
		register_deactivation_hook( NITROSPARK_PLUGIN_FILE, [ $this, 'deactivate' ] );

		// Guards for the restricted NitroSpark publisher account.
		NitroSpark\Core\ServiceUser::register_hooks();

		// Insights (nothing runs until the site is connected): table upgrades,
		// the article view counter and its daily job.
		add_action( 'plugins_loaded', [ NitroSpark\Insights\Settings::class, 'keep_older_sites_off' ], 5 );
		add_action( 'plugins_loaded', [ NitroSpark\Insights\Features::class, 'prepare' ], 6 );
		add_action( 'plugins_loaded', [ NitroSpark\Insights\Schema::class, 'maybe_upgrade' ] );
		NitroSpark\Insights\Tracker::register_hooks();
		NitroSpark\Insights\Traffic::register_hooks();
		NitroSpark\Insights\Sender::register_hooks();
		NitroSpark\Insights\VisitorNotice::register_hooks();

		// Order data is read with wc_get_orders() and the Analytics lookup
		// tables, both of which work with HPOS.
		add_action( 'before_woocommerce_init', [ $this, 'declare_woocommerce_compatibility' ] );

		// Boot REST API.
		$api = new NitroSpark\Core\Api();
		$api->init();

		if ( is_admin() ) {
			$menu = new NitroSpark\Admin\Menu();
			$menu->register();

			$assets = new NitroSpark\Admin\Assets();
			$assets->register();

			$notice = new NitroSpark\Admin\FeatureNotice();
			$notice->register();
		}
	}

	public function activate(): void {
		flush_rewrite_rules();
	}

	public function deactivate(): void {
		NitroSpark\Insights\Traffic::unschedule();
		NitroSpark\Insights\Sender::unschedule();
		flush_rewrite_rules();
	}

	public function declare_woocommerce_compatibility(): void {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', NITROSPARK_PLUGIN_FILE, true );
		}
	}

}
