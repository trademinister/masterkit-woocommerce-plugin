<?php
/**
 * Connection banners: one per page, the most important one. The order is set in pick().
 *
 * "Site address changed", "Access lost" and "Waiting for a top-up" are visible on all wp-admin pages for manage_woocommerce:
 * no receipts are issued while they apply.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Admin;

use MasterKasa\Connection;
use MasterKasa\Install\Schema;
use MasterKasa\Offer;
use MasterKasa\Receipts\Fx;

defined( 'ABSPATH' ) || exit;

/*
 * The plugin's own registers table: WordPress has no API for it. The name is a Schema constant passed via %i.
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * Selection and output of the banner.
 */
final class Banners {

	/**
	 * Registers hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_notices', array( __CLASS__, 'global_notice' ) );
	}

	/**
	 * State used to choose the banner (database and options only).
	 *
	 * @return array<string,mixed>
	 */
	public static function state() {
		global $wpdb;
		$row       = Connection::get();
		$connected = Connection::is_connected();
		if ( $connected && $row && 'SITE_URL_CHANGED' === $row->setup_status && Connection::site_matches( $row ) ) {
			// The address was restored: lift the stop right away without waiting for the background job.
			Connection::background_allowed();
			$row = Connection::get();
		}
		$status = $row ? (string) $row->setup_status : 'NONE';
		if ( $connected && 'ACCESS_LOST' !== $status && ! Connection::site_matches( $row ) ) {
			$status = 'SITE_URL_CHANGED';
		}
		$confirm = $connected ? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE key_confirm_required = %d', Schema::table_name( $wpdb->prefix, 'registers' ), 1 ) ) : 0;
		$offer   = Offer::get();
		return array(
			'connected'      => $connected,
			'status'         => $status,
			'error'          => $row && $row->setup_error ? (string) $row->setup_error : '',
			'next_at'        => $row ? $row->setup_next_at : null,
			'confirm_keys'   => $confirm,
			'offer_required' => $offer && ! empty( $offer['acceptRequired'] ),
			'offer_limited'  => $offer && ! empty( $offer['restricted'] ),
			'key_days'       => $connected ? Connection::key_days_left( $row ) : null,
			'new_methods'    => $connected ? \MasterKasa\Settings\PaymentMethods::unacknowledged() : array(),
			'funds'          => $connected ? \MasterKasa\Receipts\Repo::waiting_funds() : array(
				'count'   => 0,
				'details' => array(),
			),
			'none_on'        => $connected && self::none_on(),
			'sign_error'     => $connected && \MasterKasa\Keys\Credentials::has_sign_error(),
			'cred_expiry'    => $connected ? self::cred_expiry() : null,
			'offline'        => $connected && self::offline(),
			'failed'         => $connected ? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status IN (%s, %s)', Schema::table_name( $wpdb->prefix, 'receipts' ), 'FAILED', 'NEEDS_REVIEW' ) ) : 0,
			'currency'       => function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : 'UAH',
			'fx_nbu'         => Fx::enabled(),
		);
	}

	/**
	 * Signing key that has expired or expires within 30 days (the earliest one).
	 *
	 * @return array{name:string,days:int}|null
	 */
	private static function cred_expiry() {
		$best = null;
		foreach ( \MasterKasa\Keys\Credentials::all() as $c ) {
			if ( ! $c->not_after || ! in_array( $c->status, array( 'ACTIVE', 'FROZEN' ), true ) ) {
				continue;
			}
			$days = (int) ceil( ( \MasterKasa\Store::ts( $c->not_after ) - time() ) / DAY_IN_SECONDS );
			if ( $days <= 30 && ( null === $best || $days < $best['days'] ) ) {
				$best = array(
					'name' => $c->full_name ? (string) $c->full_name : (string) $c->credential_ref,
					'days' => $days,
				);
			}
		}
		return $best;
	}

	/**
	 * The tax service is not answering the active register (lastState.dpsAvailable === false).
	 *
	 * @return bool
	 */
	private static function offline() {
		$reg = \MasterKasa\Registers\Registry::active();
		if ( ! $reg || ! $reg->last_state ) {
			return false;
		}
		$s = \MasterKasa\Store::json( $reg->last_state );
		return array_key_exists( 'dpsAvailable', $s ) && false === $s['dpsAvailable'];
	}

	/**
	 * Automatic mode is on, but no payment method creates a receipt.
	 *
	 * @return bool
	 */
	private static function none_on() {
		if ( 'AUTO' !== \MasterKasa\Settings\Settings::get( 'mode' ) ) {
			return false;
		}
		$methods = \MasterKasa\Settings\PaymentMethods::all();
		foreach ( $methods as $m ) {
			if ( (int) $m->fiscalize ) {
				return false;
			}
		}
		return (bool) $methods;
	}

	/**
	 * Which banner to show: a key or null.
	 *
	 * @param array<string,mixed> $s State (state()).
	 * @return string|null Banner key.
	 */
	public static function pick( array $s ) {
		if ( empty( $s['connected'] ) ) {
			return null;
		}
		if ( 'SITE_URL_CHANGED' === $s['status'] ) {
			return 'site_url_changed';
		}
		if ( 'ACCESS_LOST' === $s['status'] ) {
			return 'access_lost';
		}
		if ( 'READY' !== $s['status'] ) {
			return '' !== $s['error'] ? 'setup_failed' : 'setup_running';
		}
		if ( ! empty( $s['funds']['count'] ) ) {
			return 'waiting_funds';
		}
		if ( ! empty( $s['sign_error'] ) ) {
			return 'sign_error';
		}
		if ( ! empty( $s['cred_expiry'] ) && $s['cred_expiry']['days'] <= 0 ) {
			return 'key_expired';
		}
		if ( ! empty( $s['offline'] ) ) {
			return 'offline';
		}
		if ( ! empty( $s['failed'] ) ) {
			return 'failed';
		}
		if ( ! empty( $s['cred_expiry'] ) ) {
			return 'cred_expiring';
		}
		if ( $s['confirm_keys'] > 0 ) {
			return 'key_confirm';
		}
		if ( null !== $s['key_days'] && $s['key_days'] <= Connection::KEY_WARN_DAYS ) {
			return 'key_expiring';
		}
		if ( $s['offer_limited'] ) {
			return 'offer_restricted';
		}
		if ( ! empty( $s['none_on'] ) ) {
			return 'none_on';
		}
		if ( ! empty( $s['new_methods'] ) ) {
			return 'new_methods';
		}
		// With conversion at the NBU rate on, a store not in hryvnias does issue receipts.
		if ( 'UAH' !== $s['currency'] && empty( $s['fx_nbu'] ) ) {
			return 'currency';
		}
		if ( $s['offer_required'] ) {
			return 'offer_required';
		}
		/**
		 * Module banner for when the core has nothing to show (Billing: low balance). Returns the module's key;
		 * the module supplies the text and buttons through the masterkasa_banner filter.
		 *
		 * @since 0.8.0
		 * @param string|null         $pick Key or null.
		 * @param array<string,mixed> $s    Banner state.
		 */
		$extra = apply_filters( 'masterkasa_banners', null, $s );
		return is_string( $extra ) && '' !== $extra ? $extra : null;
	}

	/**
	 * Banner of the Overview tab. After an action error the other banners are not shown,
	 * except a changed site address and lost access: without their buttons the merchant cannot leave that state.
	 *
	 * @param bool $action_error An action error message was shown.
	 * @return void
	 */
	public static function render( $action_error = false ) {
		$s    = self::state();
		$pick = self::pick( $s );
		if ( $action_error && ! in_array( $pick, array( 'site_url_changed', 'access_lost' ), true ) ) {
			return;
		}
		self::output( $pick, $s, true );
	}

	/**
	 * On the other wp-admin pages, only what stops receipts is shown.
	 *
	 * @return void
	 */
	public static function global_notice() {
		if ( ! current_user_can( Page::CAP ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && 'woocommerce_page_' . Page::SLUG === $screen->id && 'overview' === Page::current_tab() ) {
			return; // Overview shows the same banner with buttons.
		}
		$s    = self::state();
		$pick = self::pick( $s );
		if ( in_array( $pick, array( 'site_url_changed', 'access_lost', 'waiting_funds' ), true ) ) {
			$on_page = $screen && 'woocommerce_page_' . Page::SLUG === $screen->id;
			self::output( $pick, $s, $on_page );
		}
	}

	/**
	 * Banner markup.
	 *
	 * @param string|null         $pick    Key.
	 * @param array<string,mixed> $s       State.
	 * @param bool                $actions Action buttons (on the plugin page) or a link to the tab.
	 * @return void
	 */
	private static function output( $pick, array $s, $actions ) {
		if ( null === $pick ) {
			return;
		}
		if ( 'new_methods' === $pick ) {
			\MasterKasa\Admin\Tabs\Settings::render_new_methods_banner( true );
			return;
		}
		$tone = 'info';
		$text = '';
		switch ( $pick ) {
			case 'site_url_changed':
				$tone = 'error';
				$text = __( 'The site address has changed since it was connected to Kasa, so MasterKasa has stopped issuing receipts. If this is the same shop on a new address, confirm the new address. If this is a copy of the site (staging, backup), remove the Kasa keys from this copy.', 'masterkasa' );
				break;
			case 'access_lost':
				$tone = 'error';
				$text = __( 'Kasa no longer accepts the access key of this site: the site was disconnected in Kasa or connected again from another place. MasterKasa has stopped sending requests to Kasa. Connect to Kasa again.', 'masterkasa' );
				break;
			case 'setup_failed':
				$tone = 'warning';
				/* translators: %s: error text. */
				$text = sprintf( __( 'We could not finish setting up Kasa: %s', 'masterkasa' ), $s['error'] );
				break;
			case 'setup_running':
				$text = __( 'Setting up your register in MasterKit Kasa…', 'masterkasa' );
				break;
			case 'waiting_funds':
				$tone = 'error';
				$d    = (array) $s['funds']['details'];
				$text = isset( $d['available'], $d['required'] )
					/* translators: 1: number of receipts, 2: balance, 3: required sum. */
					? sprintf( __( 'Receipts are paused: %1$d waiting. The Kasa balance has %2$s UAH, %3$s UAH is needed. After a top-up they go out automatically within an hour.', 'masterkasa' ), (int) $s['funds']['count'], (string) $d['available'], (string) $d['required'] )
					/* translators: %d: number of receipts. */
					: sprintf( __( 'Receipts are paused: %d waiting for a top-up of the Kasa balance. After a top-up they go out automatically within an hour.', 'masterkasa' ), (int) $s['funds']['count'] );
				break;
			case 'none_on':
				$tone = 'warning';
				$text = __( 'No payment method creates a receipt, so in automatic mode every order is skipped. Switch on “Create a receipt” for the methods you actually get paid through.', 'masterkasa' );
				break;
			case 'currency':
				$tone = 'warning';
				/* translators: %s: currency code. */
				$text = sprintf( __( 'Your store currency is %s. Fiscal receipts are issued in hryvnias only, so automatic mode is off.', 'masterkasa' ), (string) $s['currency'] ) . ' ' . __( 'To issue them at the NBU rate, turn on “Orders in another currency” in Settings.', 'masterkasa' );
				break;
			case 'key_expired':
				$tone = 'error';
				/* translators: %s: key name. */
				$text = sprintf( __( 'Signing key «%s» has expired — fiscal receipts are paused.', 'masterkasa' ), (string) $s['cred_expiry']['name'] );
				break;
			case 'offline':
				$tone = 'error';
				$text = __( 'The tax service is not answering. Receipts are queued and will go out automatically.', 'masterkasa' );
				break;
			case 'failed':
				$tone = 'warning';
				/* translators: %d: number of receipts. */
				$text = sprintf( _n( '%d receipt needs your attention.', '%d receipts need your attention.', (int) $s['failed'], 'masterkasa' ), (int) $s['failed'] );
				break;
			case 'cred_expiring':
				$tone = 'warning';
				/* translators: 1: key name, 2: days. */
				$text = sprintf( __( 'Signing key «%1$s» expires in %2$d days — rotate it before the tape stops.', 'masterkasa' ), (string) $s['cred_expiry']['name'], (int) $s['cred_expiry']['days'] );
				break;
			case 'sign_error':
				$tone = 'error';
				$text = __( 'The DepositSign token no longer works. Replace it on the Kasa page.', 'masterkasa' );
				break;
			case 'key_confirm':
				$tone = 'warning';
				$text = __( 'A register key must be confirmed on the Kasa page: receipts on that register wait until then.', 'masterkasa' );
				break;
			case 'offer_restricted':
				$tone = 'warning';
				$text = __( 'Top-ups and new registers are unavailable until you accept the new version of the public offer. Receipts keep working.', 'masterkasa' );
				break;
			case 'offer_required':
				$text = __( 'Kasa has published a new version of the public offer. Accept it to keep creating registers.', 'masterkasa' );
				break;
			case 'key_expiring':
				$tone = 'warning';
				$text = sprintf(
					/* translators: %d: days until the access key expires. */
					__( 'The Kasa access key of this site expires in %d days. Update it on the Connection tab.', 'masterkasa' ),
					max( 0, (int) $s['key_days'] )
				);
				break;
		}
		/**
		 * Text and extra markup of the banner: a module extends core banners (a link to its own
		 * tab) and supplies the text of its own banners.
		 *
		 * @since 0.8.0
		 * @param array<string,string> $banner  tone, text, after: tone, text, markup after the text (buttons, links).
		 * @param string               $pick    Banner key.
		 * @param array<string,mixed>  $s       State.
		 * @param bool                 $actions Plugin page (buttons) or another wp-admin page.
		 */
		$banner = apply_filters(
			'masterkasa_banner',
			array(
				'tone'  => $tone,
				'text'  => $text,
				'after' => '',
			),
			$pick,
			$s,
			$actions
		);
		$tone   = isset( $banner['tone'] ) ? (string) $banner['tone'] : $tone;
		$text   = isset( $banner['text'] ) ? (string) $banner['text'] : $text;
		$after  = isset( $banner['after'] ) ? (string) $banner['after'] : '';
		if ( '' === $text ) {
			return;
		}
		echo '<div class="notice notice-' . esc_attr( $tone ) . ' masterkasa-banner" data-banner="' . esc_attr( $pick ) . '"><p><strong>' . esc_html__( 'MasterKasa', 'masterkasa' ) . ':</strong> ' . esc_html( $text ) . '</p>';
		if ( '' !== $after ) {
			echo '<p>' . wp_kses_post( $after ) . '</p>';
		}
		if ( ! $actions ) {
			echo '<p><a class="button" href="' . esc_url( Page::url( 'connection' ) ) . '">' . esc_html__( 'Open MasterKasa connection', 'masterkasa' ) . '</a></p></div>';
			return;
		}
		echo '<div class="masterkasa-actions">';
		switch ( $pick ) {
			case 'site_url_changed':
				Page::button( 'masterkasa_change_site_start', __( 'This is the same site', 'masterkasa' ) );
				Page::button( 'masterkasa_forget_copy', __( 'This is a copy of the site', 'masterkasa' ), 'secondary', array(), __( 'Remove the Kasa keys from this copy? The original site keeps working; Kasa is not contacted.', 'masterkasa' ) );
				echo '</div><p class="description">' . esc_html__( 'Kasa confirms the new address through its page and returns you to the old address. If the old address no longer opens, click “Connect again” on the Connection tab and choose the same organization: its keys will be issued for the new address.', 'masterkasa' ) . '</p><div>';
				break;
			case 'access_lost':
				Page::button( 'masterkasa_connect_start', __( 'Connect again', 'masterkasa' ) );
				break;
			case 'setup_failed':
				// 409 OFFER_ACCEPT_REQUIRED when creating the register: a retry will not help, the offer must be accepted.
				if ( $s['offer_required'] ) {
					Page::button( 'masterkasa_offer_start', __( 'Accept the new offer version', 'masterkasa' ) );
				}
				Page::button( 'masterkasa_setup_retry', __( 'Try again', 'masterkasa' ), $s['offer_required'] ? 'secondary' : 'primary' );
				break;
			case 'none_on':
			case 'currency':
				echo '<a class="button" href="' . esc_url( Page::url( 'settings' ) ) . '">' . esc_html__( 'Open settings', 'masterkasa' ) . '</a>';
				break;
			case 'failed':
				echo '<a class="button button-primary" href="' . esc_url(
					Page::url(
						'receipts',
						array(
							'rtab'  => 'failed',
							'range' => 'all',
						)
					)
				) . '">' . esc_html__( 'Open the receipt log', 'masterkasa' ) . '</a>';
				break;
			case 'key_expired':
			case 'cred_expiring':
				echo '<a class="button button-primary" href="' . esc_url( Page::url( 'keys' ) ) . '">' . esc_html__( 'Open signing keys', 'masterkasa' ) . '</a>';
				break;
			case 'sign_error':
				echo '<a class="button button-primary" href="' . esc_url( Page::url( 'keys' ) ) . '">' . esc_html__( 'Open signing keys', 'masterkasa' ) . '</a>';
				break;
			case 'key_confirm':
				echo '<a class="button button-primary" href="' . esc_url( Page::url( 'connection' ) ) . '">' . esc_html__( 'Open MasterKasa connection', 'masterkasa' ) . '</a>';
				break;
			case 'offer_restricted':
			case 'offer_required':
				Page::button( 'masterkasa_offer_start', __( 'Accept the new offer version', 'masterkasa' ) );
				echo '<a href="' . esc_url( Page::OFFER_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Public offer of MasterKasa', 'masterkasa' ) . '</a>';
				break;
			case 'key_expiring':
				Page::button( 'masterkasa_rotate_start', __( 'Update the access key', 'masterkasa' ) );
				break;
		}
		echo '</div></div>';
	}
}
