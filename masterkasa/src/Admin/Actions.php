<?php
/**
 * Handlers of the screen buttons (admin-post.php): nonce and manage_woocommerce on every one.
 * Also the single return point from the Kasa pages (admin-post.php?action=masterkasa_connect).
 *
 * @package MasterKasa
 */

namespace MasterKasa\Admin;

use MasterKasa\Admin\Tabs\Settings as SettingsTab;
use MasterKasa\Connect;
use MasterKasa\Connection;
use MasterKasa\Jobs;
use MasterKasa\Kasa\KasaException;
use MasterKasa\Kep\Confirm;
use MasterKasa\Lifecycle;
use MasterKasa\Offer;
use MasterKasa\Receipts\TestReceipt;
use MasterKasa\Setup;

defined( 'ABSPATH' ) || exit;

/**
 * Actions.
 */
final class Actions {

	/** Return URL parameters from the Kasa pages. */
	const CALLBACK_PARAMS = array( 'code', 'state', 'error', 'offer', 'kep', 'challenge', 'credential' );

	/**
	 * Registers the admin-post hooks.
	 *
	 * @return void
	 */
	public static function init() {
		$map = array(
			'masterkasa_connect_start'      => 'connect_start',
			Connect::CALLBACK_ACTION        => 'callback',
			'masterkasa_offer_start'        => 'offer_start',
			'masterkasa_setup_retry'        => 'setup_retry',
			'masterkasa_refresh'            => 'refresh',
			'masterkasa_disconnect_start'   => 'disconnect_start',
			'masterkasa_change_site_start'  => 'change_site_start',
			'masterkasa_forget_copy'        => 'forget_copy',
			'masterkasa_rotate_start'       => 'rotate_start',
			'masterkasa_register_key_start' => 'register_key_start',
			'masterkasa_confirm_restart'    => 'confirm_restart',
			'masterkasa_confirm_dismiss'    => 'confirm_dismiss',
			'masterkasa_test_receipt'       => 'test_receipt',
			'masterkasa_receipt_refresh'    => 'receipt_refresh',
			SettingsTab::SAVE_ACTION        => 'settings_save',
		);
		foreach ( $map as $action => $method ) {
			add_action( 'admin_post_' . $action, array( __CLASS__, $method ) );
		}
	}

	/**
	 * Checks the capability and the nonce; without them WordPress refuses the request.
	 *
	 * @param string $action Nonce action.
	 * @return void
	 */
	public static function guard( $action ) {
		self::require_cap();
		check_admin_referer( $action );
	}

	/**
	 * Requires the manage_woocommerce capability.
	 *
	 * @return void
	 */
	private static function require_cap() {
		if ( ! current_user_can( Page::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'masterkasa' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * Returns to a tab.
	 *
	 * @param string                   $tab  Tab.
	 * @param array<string,string|int> $args Extra URL parameters.
	 * @return void
	 */
	public static function back( $tab = 'overview', array $args = array() ) {
		// The URL is built by admin_url(). wp_safe_redirect checks the host against home_url(): when the site address
		// has changed but the admin is still on the old host (SITE_URL_CHANGED), it would redirect to /wp-admin/.
		// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- the plugin's own page in this site's admin (admin_url).
		wp_redirect( Page::url( $tab, $args ) );
		exit;
	}

	/**
	 * Redirects to a Kasa page (external host, URL built by the plugin).
	 *
	 * @param string $url URL.
	 * @return void
	 */
	public static function away( $url ) {
		// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Kasa page (MASTERKASA_API_URL) per the Kasa connection protocol, URL built by the plugin.
		wp_redirect( $url );
		exit;
	}

	/**
	 * Tab of the action after signing: keys and accountant access have their own tabs.
	 *
	 * @param array<string,mixed> $pending Pending transition.
	 * @return string
	 */
	public static function tab_of( array $pending ) {
		$after = isset( $pending['after'] ) ? (string) $pending['after'] : '';
		if ( 'credential' === $after ) {
			return 'keys';
		}
		if ( 0 === strpos( $after, 'reader_' ) ) {
			return 'settings';
		}
		return 'issue_registrar_key' === $after ? 'registers' : 'connection';
	}

	/**
	 * Action error → message and return.
	 *
	 * @param KasaException $e   Error.
	 * @param string        $tab Tab.
	 * @return void
	 */
	public static function fail( KasaException $e, $tab ) {
		Page::notice( 'error', $e->merchant_message() );
		self::back( $tab );
	}

	/**
	 * Result of starting a confirmation: redirect to Kasa or (KEP not needed) a message.
	 *
	 * @param array<string,mixed> $start Result of Confirm::start or Lifecycle::start_*.
	 * @param string              $tab   Tab.
	 * @return void
	 */
	public static function follow( array $start, $tab ) {
		if ( ! empty( $start['url'] ) ) {
			self::away( (string) $start['url'] );
		}
		if ( ! empty( $start['next'] ) ) {
			if ( ! empty( $start['message'] ) ) {
				Page::notice( 'info', (string) $start['message'] );
			}
			self::away( (string) $start['next'] );
		}
		Page::notice( 'success', isset( $start['message'] ) ? (string) $start['message'] : __( 'Done.', 'masterkasa' ) );
		self::back( $tab );
	}

	/**
	 * "Connect to Kasa" / "Connect again".
	 *
	 * @return void
	 */
	public static function connect_start() {
		self::guard( 'masterkasa_connect_start' );
		self::away( Connect::start_url( get_current_user_id(), 'connect' ) );
	}

	/**
	 * "Accept the new offer version": /connect?intent=offer.
	 *
	 * @return void
	 */
	public static function offer_start() {
		self::guard( 'masterkasa_offer_start' );
		self::away( Connect::start_url( get_current_user_id(), 'offer' ) );
	}

	/**
	 * Return from any Kasa page. Forgery protection is the state checked against the user's transient
	 * (OAuth 2.0 / PKCE); branching is by the intent from the same transient.
	 *
	 * @return void
	 */
	public static function callback() {
		self::require_cap();
		$query = array();
		foreach ( self::CALLBACK_PARAMS as $key ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- protected by the state from the user's transient (Connect::take).
			$query[ $key ] = isset( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';
		}
		$user = get_current_user_id();
		try {
			$pending = Connect::take( $user, $query );
		} catch ( KasaException $e ) {
			self::fail( $e, 'connection' );
			return;
		}
		$intent = isset( $pending['intent'] ) ? (string) $pending['intent'] : 'connect';

		if ( 'offer' === $intent ) {
			if ( ! Connect::offer_accepted( $query ) ) {
				Page::notice( 'error', __( 'Kasa did not confirm accepting the offer. Try again.', 'masterkasa' ) );
				self::back( 'connection' );
			}
			if ( Connection::background_allowed() ) {
				Offer::refresh_quietly();
				/**
				 * The new offer version was accepted on the Kasa page (the Billing module refreshes the balance and terms).
				 *
				 * @since 0.8.0
				 */
				do_action( 'masterkasa_offer_accepted' );
				$row = Connection::get();
				if ( $row && 'READY' !== $row->setup_status ) {
					// The register was blocked by 409 OFFER_ACCEPT_REQUIRED: setup continues from the start of the step.
					Connection::update(
						array(
							'setup_error'   => null,
							'setup_next_at' => null,
						)
					);
					Jobs::schedule_setup( 0 );
				}
			}
			Page::notice( 'success', __( 'The new version of the public offer is accepted.', 'masterkasa' ) );
			self::back( 'overview' );
		}

		if ( 'confirm' === $intent ) {
			try {
				$result = Confirm::finish( $pending, $query );
			} catch ( KasaException $e ) {
				// The call failed: remember it in order to offer "Start again".
				$pending['failed'] = $e->error_code;
				$pending['state']  = Connect::new_state();
				Connect::remember( $user, $pending );
				self::fail( $e, self::tab_of( $pending ) );
				return;
			}
			self::follow( $result, isset( $result['tab'] ) ? (string) $result['tab'] : self::tab_of( $pending ) );
			return;
		}

		try {
			$result = Connect::exchange( $pending, $query );
		} catch ( KasaException $e ) {
			self::fail( $e, 'connection' );
			return;
		}
		Setup::run_first_step();
		Jobs::schedule_setup( 0 );
		Page::notice(
			'success',
			$result['created']
				? __( 'The site is connected to Kasa. Setup of the test register continues in the background; this takes up to a minute.', 'masterkasa' )
				: __( 'The site is connected to Kasa again. New register keys are being issued in the background; this takes up to a minute.', 'masterkasa' )
		);
		self::back( 'overview' );
	}

	/**
	 * "Retry now": runs the setup job immediately.
	 *
	 * @return void
	 */
	public static function setup_retry() {
		self::guard( 'masterkasa_setup_retry' );
		Connection::update(
			array(
				'setup_error'   => null,
				'setup_next_at' => null,
			)
		);
		Jobs::schedule_setup( 0 );
		Page::notice( 'info', __( 'Setup is restarted in the background. Refresh the page in a minute.', 'masterkasa' ) );
		self::back( 'overview' );
	}

	/**
	 * "Update from Kasa": owner, offer, address check (no MFA, fast reads).
	 *
	 * @return void
	 */
	public static function refresh() {
		self::guard( 'masterkasa_refresh' );
		if ( ! Connection::background_allowed() ) {
			Page::notice( 'warning', (string) Messages::text( Connection::is_connected() ? 'SITE_URL_CHANGED' : 'NOT_CONNECTED' ) );
			self::back( 'connection' );
		}
		try {
			Setup::refresh_tenant();
			Offer::refresh();
		} catch ( KasaException $e ) {
			self::fail( $e, 'connection' );
			return;
		}
		Page::notice( 'success', __( 'Connection details are updated from Kasa.', 'masterkasa' ) );
		self::back( 'connection' );
	}

	/**
	 * "Disconnect from Kasa": confirmed on the Kasa page.
	 *
	 * @return void
	 */
	public static function disconnect_start() {
		self::guard( 'masterkasa_disconnect_start' );
		try {
			self::follow( Lifecycle::start_disconnect( get_current_user_id() ), 'connection' );
		} catch ( KasaException $e ) {
			self::fail( $e, 'connection' );
		}
	}

	/**
	 * "This is the same site".
	 *
	 * @return void
	 */
	public static function change_site_start() {
		self::guard( 'masterkasa_change_site_start' );
		try {
			self::follow( Lifecycle::start_change_site( get_current_user_id() ), 'connection' );
		} catch ( KasaException $e ) {
			self::fail( $e, 'connection' );
		}
	}

	/**
	 * "This is a copy of the site": local only.
	 *
	 * @return void
	 */
	public static function forget_copy() {
		self::guard( 'masterkasa_forget_copy' );
		self::follow( Lifecycle::forget_copy(), 'connection' );
	}

	/**
	 * "Update the access key".
	 *
	 * @return void
	 */
	public static function rotate_start() {
		self::guard( 'masterkasa_rotate_start' );
		if ( ! Connection::background_allowed() ) {
			Page::notice( 'warning', (string) Messages::text( 'SITE_URL_CHANGED' ) );
			self::back( 'connection' );
		}
		try {
			self::follow( Lifecycle::start_rotation( get_current_user_id() ), 'connection' );
		} catch ( KasaException $e ) {
			self::fail( $e, 'connection' );
		}
	}

	/**
	 * "Confirm the register key".
	 *
	 * @return void
	 */
	public static function register_key_start() {
		self::guard( 'masterkasa_register_key_start' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce is checked in guard().
		$fn = isset( $_POST['fiscal_number'] ) ? preg_replace( '/[^0-9A-Za-z-]/', '', sanitize_text_field( wp_unslash( $_POST['fiscal_number'] ) ) ) : '';
		try {
			self::follow( Lifecycle::start_register_key( get_current_user_id(), (string) $fn ), 'connection' );
		} catch ( KasaException $e ) {
			self::fail( $e, 'connection' );
		}
	}

	/**
	 * "Start again": the same action with a new challenge.
	 *
	 * @return void
	 */
	public static function confirm_restart() {
		self::guard( 'masterkasa_confirm_restart' );
		$user    = get_current_user_id();
		$pending = Connect::pending( $user );
		if ( ! $pending || 'confirm' !== ( isset( $pending['intent'] ) ? $pending['intent'] : '' ) ) {
			self::back( 'connection' );
		}
		$pending['failed'] = isset( $pending['failed'] ) ? $pending['failed'] : 'restart';
		Connect::remember( $user, $pending );
		$origin = isset( $pending['redirect_uri'] ) ? (string) $pending['redirect_uri'] : null;
		try {
			$start = Confirm::start( $user, (string) $pending['action'], (array) $pending['params'], (string) $pending['after'], $origin, isset( $pending['extra'] ) ? (array) $pending['extra'] : array() );
			if ( ! empty( $start['now'] ) ) {
				Connect::forget( $user );
				$start = Confirm::run( (string) $pending['after'], (array) $pending['params'], null, isset( $pending['extra'] ) ? (array) $pending['extra'] : array() );
			}
			self::follow( $start, 'connection' );
		} catch ( KasaException $e ) {
			self::fail( $e, 'connection' );
		}
	}

	/**
	 * Removes an unfinished confirmation from the screen.
	 *
	 * @return void
	 */
	public static function confirm_dismiss() {
		self::guard( 'masterkasa_confirm_dismiss' );
		Connect::forget( get_current_user_id() );
		self::back( 'connection' );
	}

	/**
	 * "Print a test receipt".
	 *
	 * @return void
	 */
	public static function test_receipt() {
		self::guard( 'masterkasa_test_receipt' );
		try {
			$row = TestReceipt::issue();
		} catch ( KasaException $e ) {
			$text = Messages::text( $e->error_code );
			Page::notice( 'error', null !== $text ? $text : __( 'The test register is not ready yet.', 'masterkasa' ) );
			self::back( 'overview' );
			return;
		}
		if ( $row && 'ISSUED' === $row->status ) {
			Page::notice( 'success', __( 'The test receipt is issued.', 'masterkasa' ) );
		} elseif ( $row && 'SUBMITTED' === $row->status ) {
			Page::notice( 'info', __( 'Kasa accepted the receipt and is processing it. Check the status in a few seconds.', 'masterkasa' ) );
		} elseif ( $row && 'NETWORK' === $row->last_error_code ) {
			Page::notice( 'error', __( 'The test receipt was not issued: Kasa is not reachable from this site. Check that the server can make outgoing HTTPS requests and try again.', 'masterkasa' ) );
		} else {
			/* translators: %s: error text from Kasa. */
			Page::notice( 'error', sprintf( __( 'The test receipt was not issued: %s', 'masterkasa' ), $row ? (string) $row->last_error : '' ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce is checked by guard().
		if ( isset( $_POST['from'] ) && 'wizard' === $_POST['from'] ) {
			self::back(
				'overview',
				array(
					'wizard' => 1,
					'step'   => 'test',
				)
			);
		}
		// An issued or accepted receipt opens its card right away.
		if ( $row && in_array( $row->status, array( 'ISSUED', 'SUBMITTED', 'PENDING' ), true ) ) {
			self::back( 'receipts', array( 'receipt' => (int) $row->id ) );
		}
		self::back( 'overview' );
	}

	/**
	 * "Save settings".
	 *
	 * @return void
	 */
	public static function settings_save() {
		self::guard( SettingsTab::SAVE_ACTION );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce is checked in guard(); fields are sanitized in SettingsTab::save().
		$post = wp_unslash( $_POST );
		SettingsTab::save( (array) $post, get_current_user_id() );
		Page::notice( 'success', __( 'Settings saved.', 'masterkasa' ) );
		self::back( 'settings' );
	}

	/**
	 * "Check status" of a receipt that Kasa accepted without a result.
	 *
	 * @return void
	 */
	public static function receipt_refresh() {
		self::guard( 'masterkasa_receipt_refresh' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce is checked in guard() via check_admin_referer().
		$id = isset( $_POST['receipt'] ) ? absint( $_POST['receipt'] ) : 0;
		if ( $id ) {
			TestReceipt::refresh( $id );
		}
		self::back( 'overview' );
	}
}
