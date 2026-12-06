<?php
/**
 * WooCommerce → MasterKasa screen: one menu item, sections are tabs (?page=masterkasa&tab=…).
 *
 * The screen only reads the plugin's database and options; Kasa is called by the action handlers (Admin\Actions),
 * Action Scheduler jobs and the webhook. Tabs: tabs().
 *
 * @package MasterKasa
 */

namespace MasterKasa\Admin;

use MasterKasa\Admin\Tabs\Connection as ConnectionTab;
use MasterKasa\Admin\Tabs\Help;
use MasterKasa\Admin\Tabs\Overview;
use MasterKasa\Admin\Tabs\Settings as SettingsTab;
use MasterKasa\Install\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Menu item, tabs and shared markup elements.
 */
final class Page {

	/** Page slug. */
	const SLUG = 'masterkasa';

	/** Required capability. */
	const CAP = 'manage_woocommerce';

	/** MasterKasa public offer URL. */
	const OFFER_URL = 'https://kasa.masterkit.ua/offer';

	/** Support email. */
	const SUPPORT_EMAIL = 'partner@masterkit.ua';

	/**
	 * Registers the admin hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		Actions::init();
		RegisterActions::init();
		\MasterKasa\Admin\Tabs\Overview::init();
		Banners::init();
	}

	/**
	 * Tabs of this version: slug → title.
	 *
	 * @return array<string,string>
	 */
	public static function tabs() {
		/**
		 * Tabs of the MasterKasa page: slug → title. Modules (Billing) add their own.
		 *
		 * @since 0.3.0
		 * @param array<string,string> $tabs Tabs.
		 */
		return (array) apply_filters(
			'masterkasa_tabs',
			array(
				'overview'   => __( 'Overview', 'masterkasa' ),
				'receipts'   => __( 'Receipts', 'masterkasa' ),
				'settings'   => __( 'Settings', 'masterkasa' ),
				'registers'  => __( 'Registers', 'masterkasa' ),
				'keys'       => __( 'Signing keys', 'masterkasa' ),
				'connection' => __( 'Connection', 'masterkasa' ),
				'help'       => __( 'Help', 'masterkasa' ),
			)
		);
	}

	/**
	 * WooCommerce → MasterKasa.
	 *
	 * @return void
	 */
	public static function register_menu() {
		add_submenu_page(
			'woocommerce',
			__( 'MasterKasa', 'masterkasa' ),
			__( 'MasterKasa', 'masterkasa' ),
			self::CAP,
			self::SLUG,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Screen script and styles: confirmation of destructive actions (data-masterkasa-confirm), layout (assets/admin.css).
	 *
	 * @param string $hook Page hook.
	 * @return void
	 */
	public static function enqueue( $hook ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		// The plugin page, the product list (quick edit) and the order screen (excise stamps in the meta box).
		$order_screen = $screen && ( ( function_exists( 'wc_get_page_screen_id' ) && wc_get_page_screen_id( 'shop-order' ) === $screen->id ) || 'shop_order' === $screen->id );
		if ( 'woocommerce_page_' . self::SLUG !== $hook && ! ( 'edit.php' === $hook && $screen && 'product' === $screen->post_type ) && ! $order_screen ) {
			return;
		}
		wp_enqueue_style( 'masterkasa-admin', plugins_url( 'assets/admin.css', MASTERKASA_FILE ), array(), MASTERKASA_VERSION );
		wp_enqueue_script( 'masterkasa-admin', plugins_url( 'assets/admin.js', MASTERKASA_FILE ), array(), MASTERKASA_VERSION, true );
		wp_add_inline_script( 'masterkasa-admin', 'window.masterkasaAdmin = ' . wp_json_encode( array( 'pollError' => esc_html__( 'The status could not be refreshed. Reload the page in a minute.', 'masterkasa' ) ) ) . ';', 'before' );
	}

	/**
	 * Screen URL.
	 *
	 * @param string                   $tab  Tab.
	 * @param array<string,string|int> $args Extra parameters (view, step…).
	 * @return string
	 */
	public static function url( $tab = 'overview', array $args = array() ) {
		$url = admin_url( 'admin.php?page=' . self::SLUG . '&tab=' . rawurlencode( $tab ) );
		return $args ? add_query_arg( array_map( 'rawurlencode', array_map( 'strval', $args ) ), $url ) : $url;
	}

	/**
	 * Current tab.
	 *
	 * @return string
	 */
	public static function current_tab() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- tab selection for display only.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview';
		return isset( self::tabs()[ $tab ] ) ? $tab : 'overview';
	}

	/**
	 * Message for the current user, shown once on the screen.
	 *
	 * @param string $type    success | error | warning | info.
	 * @param string $message Text.
	 * @return void
	 */
	public static function notice( $type, $message ) {
		set_transient(
			Options::NOTICE_TRANSIENT_PREFIX . get_current_user_id(),
			array(
				'type'    => $type,
				'message' => $message,
			),
			120
		);
	}

	/**
	 * Takes the message.
	 *
	 * @return array{type:string,message:string}|null
	 */
	private static function take_notice() {
		$key    = Options::NOTICE_TRANSIENT_PREFIX . get_current_user_id();
		$notice = get_transient( $key );
		if ( ! is_array( $notice ) || empty( $notice['message'] ) ) {
			return null;
		}
		delete_transient( $key );
		return array(
			'type'    => in_array( $notice['type'], array( 'success', 'error', 'warning', 'info' ), true ) ? $notice['type'] : 'info',
			'message' => (string) $notice['message'],
		);
	}

	/**
	 * Form button that posts to admin-post.php.
	 *
	 * @param string               $action  Action.
	 * @param string               $label   Label.
	 * @param string               $type    primary | secondary | delete.
	 * @param array<string,string> $hidden  Extra fields.
	 * @param string               $confirm Confirmation text in the browser ('' means none).
	 * @return void
	 */
	public static function button( $action, $label, $type = 'primary', array $hidden = array(), $confirm = '' ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="masterkasa-inline-form"' . ( '' !== $confirm ? ' data-masterkasa-confirm="' . esc_attr( $confirm ) . '"' : '' ) . '>';
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
		foreach ( $hidden as $name => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
		}
		wp_nonce_field( $action );
		submit_button( $label, $type, 'submit', false );
		echo '</form>';
	}

	/**
	 * UTC date from the database in the site time zone.
	 *
	 * @param string|null $utc Date.
	 * @return string
	 */
	public static function date( $utc ) {
		if ( ! $utc ) {
			return '—';
		}
		$ts = strtotime( $utc . ' UTC' );
		return $ts ? (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts ) : '—';
	}

	/**
	 * Renders the screen.
	 *
	 * @return void
	 */
	public static function render() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$tab = self::current_tab();
		echo '<div class="wrap masterkasa"><h1>' . esc_html__( 'MasterKasa', 'masterkasa' ) . '</h1>';
		echo '<nav class="nav-tab-wrapper" aria-label="' . esc_attr__( 'MasterKasa sections', 'masterkasa' ) . '">';
		foreach ( self::tabs() as $slug => $title ) {
			echo '<a href="' . esc_url( self::url( $slug ) ) . '" class="nav-tab' . ( $slug === $tab ? ' nav-tab-active" aria-current="page' : '' ) . '">' . esc_html( $title ) . '</a>';
		}
		echo '</nav>';

		$notice = self::take_notice();
		if ( $notice ) {
			echo '<div class="notice notice-' . esc_attr( $notice['type'] ) . '"><p>' . esc_html( $notice['message'] ) . '</p></div>';
		}

		if ( has_action( 'masterkasa_render_tab_' . $tab ) ) {
			/**
			 * Module tab (masterkasa_tabs): the module renders it itself.
			 *
			 * @since 0.8.0
			 */
			do_action( 'masterkasa_render_tab_' . $tab );
			echo '</div>';
			return;
		}
		switch ( $tab ) {
			case 'connection':
				ConnectionTab::render();
				break;
			case 'help':
				Help::render();
				break;
			case 'settings':
				SettingsTab::render();
				break;
			case 'registers':
				\MasterKasa\Admin\Tabs\Registers::render();
				break;
			case 'keys':
				\MasterKasa\Admin\Tabs\Keys::render();
				break;
			case 'receipts':
				\MasterKasa\Admin\Tabs\Receipts::render();
				break;
			default:
				// phpcs:disable WordPress.Security.NonceVerification.Recommended -- screen view selection, read only.
				$wizard = isset( $_GET['wizard'] );
				$step   = isset( $_GET['step'] ) ? sanitize_key( wp_unslash( $_GET['step'] ) ) : null;
				// The wizard opens by itself when the merchant comes without a tab and setup is not finished.
				if ( ! isset( $_GET['tab'] ) && ! $notice && \MasterKasa\Connection::is_connected() && ! Guide::complete( Guide::steps() ) ) {
					$wizard = true;
				}
				// phpcs:enable WordPress.Security.NonceVerification.Recommended
				if ( $wizard ) {
					Overview::render_wizard( $step );
					break;
				}
				// On an action error the banners below are not shown, except for a changed site address and lost access.
				Overview::render( $notice && 'error' === $notice['type'] );
		}
		echo '</div>';
	}
}
