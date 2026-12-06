<?php
/**
 * Plugin entry point.
 *
 * @package MasterKasa
 */

namespace MasterKasa;

use MasterKasa\Admin\Page;
use MasterKasa\Install\Installer;

defined( 'ABSPATH' ) || exit;

/**
 * Hook registration.
 */
final class Plugin {

	/**
	 * Add the hooks. Called once from masterkasa.php.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'before_woocommerce_init', array( __CLASS__, 'declare_compatibility' ) );
		add_action( 'plugins_loaded', array( __CLASS__, 'on_plugins_loaded' ) );
		add_action( 'init', array( __CLASS__, 'load_textdomain' ) );
		add_action( 'wp_initialize_site', array( Installer::class, 'on_new_site' ), 200 );
	}

	/**
	 * HPOS and the cart/checkout blocks.
	 *
	 * @return void
	 */
	public static function declare_compatibility() {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', MASTERKASA_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', MASTERKASA_FILE, true );
		}
	}

	/**
	 * Schema migration and, if WooCommerce is active, the screens.
	 *
	 * @return void
	 */
	public static function on_plugins_loaded() {
		Installer::maybe_migrate();
		add_action( 'admin_notices', array( __CLASS__, 'notice_install_failed' ) );

		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action( 'admin_notices', array( __CLASS__, 'notice_woocommerce_missing' ) );
			return;
		}

		Events::init();
		Connection::init();
		Jobs::init();
		Webhook::init();
		Health::init();
		Product\Fields::init();
		Receipts\Queue::init();
		Mail\Outbox::init();
		Dictionaries\Katottg::init();
		Registers\Shifts::init();
		Receipts\Delivery::init();
		Receipts\CustomerLinks::init();
		Privacy::init();
		Rest\Status::init();
		Rest\Qr::init();
		self::load_modules();
		add_action( 'admin_init', array( __CLASS__, 'privacy_policy' ) );
		add_action( 'activated_plugin', array( __CLASS__, 'gateways_may_change' ) );
		add_action( 'admin_init', array( __CLASS__, 'sync_gateways_if_needed' ) );
		if ( is_admin() ) {
			Page::init();
			Admin\Orders::init();
		}
	}

	/**
	 * Separable modules: a src/<Module>/ directory with Module.php. A build without a module simply does
	 * not contain the directory; the core does not depend on it and calls it only through its own
	 * masterkasa_* filters and actions.
	 *
	 * @return void
	 */
	private static function load_modules() {
		$modules = glob( plugin_dir_path( MASTERKASA_FILE ) . 'src/*/Module.php' );
		foreach ( is_array( $modules ) ? $modules : array() as $file ) {
			/**
			 * Whether to load a module (the src/<Module>/ directory). False behaves like a build without the
			 * module (for test environments).
			 *
			 * @since 0.8.0
			 * @param bool   $load   Whether to load it.
			 * @param string $module Module directory name.
			 */
			if ( is_readable( $file ) && apply_filters( 'masterkasa_load_module', true, basename( dirname( $file ) ) ) ) {
				require_once $file;
			}
		}
		/**
		 * Modules add their hooks.
		 *
		 * @since 0.8.0
		 */
		do_action( 'masterkasa_modules_init' );
	}

	/**
	 * Text for the privacy policy: what is sent to Kasa and why.
	 *
	 * @return void
	 */
	public static function privacy_policy() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text  = '<p>' . esc_html__( 'This store issues Ukrainian fiscal receipts through the MasterKit Kasa service (kasa-api.masterkit.ua). For each receipt the store sends Kasa the order number, the items, quantities, prices, discounts, taxes and the payment method. The tax service receives the fiscal receipt; it contains no customer name or address.', 'masterkasa' ) . '</p>';
		$text .= '<p>' . esc_html__( 'If the store emails receipts, the billing email address and first name of the order are also sent to Kasa so that Kasa can send the receipt to the customer.', 'masterkasa' ) . '</p>';
		$text .= '<p>' . esc_html__( 'Fiscal receipts are accounting documents and are kept as required by the Tax Code of Ukraine.', 'masterkasa' ) . '</p>';
		wp_add_privacy_policy_content( 'MasterKasa', wp_kses_post( $text ) );
	}

	/**
	 * A plugin was activated: WooCommerce gateways may have appeared, so check them on the next admin load
	 * (new gateways are not loaded yet in the activation request).
	 *
	 * @return void
	 */
	public static function gateways_may_change() {
		set_transient( 'masterkasa_sync_gateways', 1, HOUR_IN_SECONDS );
	}

	/**
	 * Gateway check after a plugin activation.
	 *
	 * @return void
	 */
	public static function sync_gateways_if_needed() {
		if ( false === get_transient( 'masterkasa_sync_gateways' ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		delete_transient( 'masterkasa_sync_gateways' );
		Settings\PaymentMethods::sync_installed();
	}

	/**
	 * Translations for the request locale (since WP 6.5 the lookup by the file locale misses).
	 *
	 * @return void
	 */
	public static function load_textdomain() {
		$locale = determine_locale();
		$file   = plugin_dir_path( MASTERKASA_FILE ) . 'languages/masterkasa-' . $locale . '.mo';
		if ( is_readable( $file ) ) {
			load_textdomain( 'masterkasa', $file, $locale );
		}
	}

	/**
	 * Plugin tables were not created (Installer::create_missing): which ones and the database error.
	 *
	 * @return void
	 */
	public static function notice_install_failed() {
		$failed = get_option( Install\Options::INSTALL_ERROR );
		if ( ! is_array( $failed ) || empty( $failed['tables'] ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$text = sprintf(
			/* translators: %s: comma-separated table names. */
			__( 'MasterKasa could not create database tables: %s. Settings and receipts that use them do not work. MasterKasa tries again every 5 minutes; if this stays, send this message to the site administrator or the host.', 'masterkasa' ),
			implode( ', ', array_map( 'strval', (array) $failed['tables'] ) )
		);
		if ( ! empty( $failed['error'] ) ) {
			/* translators: %s: database error text. */
			$text .= ' ' . sprintf( __( 'Database error: %s', 'masterkasa' ), (string) $failed['error'] );
		}
		printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( $text ) );
	}

	/**
	 * Warning shown when WooCommerce is not active.
	 *
	 * @return void
	 */
	public static function notice_woocommerce_missing() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			esc_html__( 'MasterKasa requires WooCommerce to be installed and active.', 'masterkasa' )
		);
	}
}
