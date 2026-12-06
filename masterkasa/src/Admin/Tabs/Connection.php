<?php
/**
 * "Connection" tab: state in words, site address, owner, offer, access key expiry,
 * webhook, register keys awaiting confirmation, an unfinished confirmation on the Kasa page and
 * the actions "Update from Kasa", "Update the access key", "Connect again", "Disconnect from Kasa".
 * The screen reads only the database and options; the technical tenant_id is in Site Health → Info.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Admin\Tabs;

use MasterKasa\Admin\Banners;
use MasterKasa\Admin\Messages;
use MasterKasa\Admin\Page;
use MasterKasa\Connect;
use MasterKasa\Connection as Conn;
use MasterKasa\Events;
use MasterKasa\Health;
use MasterKasa\Install\Schema;
use MasterKasa\Offer;
use MasterKasa\Webhook;

defined( 'ABSPATH' ) || exit;

/*
 * The plugin's own registers table: WordPress has no API for it. The name is a Schema constant passed via %i.
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * "Connection" tab.
 */
final class Connection {

	/** Connection log events shown to the merchant. */
	const SHOWN_EVENTS = array( 'connect.connected', 'connect.reconnected', 'connect.disconnected', 'connect.local_wipe', 'connect.access_lost', 'connect.site_url_changed', 'connect.site_changed', 'connect.admin_key_issued', 'connect.admin_key_revoked', 'connect.setup_failed', 'register.key_issued', 'register.key_confirm_required', 'webhook.registered', 'webhook.register_failed', 'kep.confirmed' );

	/**
	 * Connection state in words.
	 *
	 * @param string $status setup_status.
	 * @param bool   $error  Whether there is a setup error.
	 * @return string
	 */
	public static function status_label( $status, $error ) {
		switch ( $status ) {
			case 'READY':
				return __( 'Ready', 'masterkasa' );
			case 'SITE_URL_CHANGED':
				return __( 'Site address changed', 'masterkasa' );
			case 'ACCESS_LOST':
				return __( 'Access to Kasa lost', 'masterkasa' );
			case 'FAILED':
				return __( 'Setup error', 'masterkasa' );
			case 'CONNECTED':
			case 'TEST_REGISTER_READY':
			case 'WEBHOOK_REGISTERED':
				return $error ? __( 'Setup error', 'masterkasa' ) : __( 'Setting up', 'masterkasa' );
		}
		return __( 'Not connected', 'masterkasa' );
	}

	/**
	 * Table row.
	 *
	 * @param string $label Label.
	 * @param string $value Value (text).
	 * @return void
	 */
	private static function tr( $label, $value ) {
		echo '<tr><th scope="row" class="masterkasa-col-label">' . esc_html( $label ) . '</th><td>' . esc_html( '' === $value ? '—' : $value ) . '</td></tr>';
	}

	/**
	 * Unfinished confirmation on the Kasa page.
	 *
	 * @return void
	 */
	private static function render_pending_confirm() {
		$pending = Connect::pending( get_current_user_id() );
		if ( ! $pending || 'confirm' !== ( isset( $pending['intent'] ) ? $pending['intent'] : '' ) ) {
			return;
		}
		$failed = isset( $pending['failed'] ) ? (string) $pending['failed'] : '';
		echo '<div class="notice notice-warning inline"><p><strong>' . esc_html__( 'Confirmation is not finished', 'masterkasa' ) . '</strong></p>';
		if ( ! empty( $pending['statement'] ) ) {
			echo '<p>' . esc_html( (string) $pending['statement'] ) . '</p>';
		}
		if ( '' !== $failed && 'restart' !== $failed ) {
			$text = Messages::text( $failed );
			if ( null !== $text ) {
				echo '<p>' . esc_html( $text ) . '</p>';
			}
		}
		echo '<div class="masterkasa-actions">';
		Page::button( 'masterkasa_confirm_restart', __( 'Start again', 'masterkasa' ) );
		Page::button( 'masterkasa_confirm_dismiss', __( 'Dismiss', 'masterkasa' ), 'secondary' );
		echo '</div></div>';
	}

	/**
	 * Renders the tab.
	 *
	 * @return void
	 */
	public static function render() {
		global $wpdb;
		if ( ! Conn::is_connected() ) {
			echo '<h2>' . esc_html__( 'Connection to Kasa', 'masterkasa' ) . '</h2>';
			self::render_pending_confirm();
			Overview::render_connect_intro();
			self::render_events();
			return;
		}
		$row   = Conn::get();
		$state = Banners::state();
		self::render_pending_confirm();

		echo '<h2>' . esc_html__( 'Connection to Kasa', 'masterkasa' ) . '</h2>';
		echo '<table class="widefat striped"><tbody>';
		self::tr( __( 'Status', 'masterkasa' ), self::status_label( (string) $state['status'], '' !== $state['error'] ) );
		if ( '' !== $state['error'] && 'READY' !== $state['status'] ) {
			self::tr( __( 'What went wrong', 'masterkasa' ), (string) $state['error'] );
		}
		if ( $row->setup_next_at && 'READY' !== $state['status'] ) {
			self::tr( __( 'Next attempt', 'masterkasa' ), Page::date( $row->setup_next_at ) );
		}
		self::tr( __( 'Organization', 'masterkasa' ), (string) $row->company_name );
		self::tr( __( 'Owner email', 'masterkasa' ), (string) $row->owner_email );
		self::tr( __( 'Owner confirmed with a signing key', 'masterkasa' ), $row->owner_confirmed ? __( 'yes', 'masterkasa' ) : __( 'no', 'masterkasa' ) );
		self::tr( __( 'Connected site address', 'masterkasa' ), (string) $row->site_url );
		if ( 'SITE_URL_CHANGED' === $state['status'] ) {
			self::tr( __( 'Current site address', 'masterkasa' ), (string) Conn::current_site_url() );
		}
		self::tr( __( 'Connected', 'masterkasa' ), Page::date( $row->connected_at ) );

		$days = Conn::key_days_left( $row );
		$key  = Page::date( $row->admin_key_expires_at );
		if ( null !== $days ) {
			/* translators: 1: date, 2: days left. */
			$key = sprintf( __( '%1$s (%2$d days left)', 'masterkasa' ), $key, max( 0, $days ) );
		}
		self::tr( __( 'Access key valid until', 'masterkasa' ), $key );

		$offer = Offer::get();
		if ( $offer ) {
			$accepted = isset( $offer['version'] ) && $offer['version'] ? (string) $offer['version'] : '—';
			if ( ! empty( $offer['acceptedAt'] ) ) {
				$ts        = strtotime( (string) $offer['acceptedAt'] );
				$accepted .= $ts ? ' · ' . wp_date( get_option( 'date_format' ), $ts ) : '';
			}
			self::tr( __( 'Accepted offer version', 'masterkasa' ), $accepted );
			if ( ! empty( $offer['acceptRequired'] ) ) {
				self::tr( __( 'New offer version', 'masterkasa' ), isset( $offer['currentVersion'] ) ? (string) $offer['currentVersion'] : '—' );
			}
		}

		$webhook = $row->kasa_webhook_id ? __( 'works: Kasa notifies the site about receipts', 'masterkasa' ) : '';
		if ( '' === $webhook ) {
			$problem = Webhook::public_url_problem();
			$webhook = null !== $problem ? Health::webhook_problem_text( $problem ) : __( 'polling: Kasa did not accept the webhook address, the plugin asks Kasa for receipt status itself.', 'masterkasa' );
		}
		self::tr( __( 'Kasa notifications', 'masterkasa' ), $webhook );
		echo '</tbody></table>';

		$pending = $wpdb->get_results( $wpdb->prepare( 'SELECT fiscal_number, name FROM %i WHERE key_confirm_required = %d', Schema::table_name( $wpdb->prefix, 'registers' ), 1 ) );
		if ( $pending ) {
			echo '<h3>' . esc_html__( 'Register keys waiting for confirmation', 'masterkasa' ) . '</h3>';
			echo '<p>' . esc_html__( 'The owner of the organization is confirmed with a signing key, so Kasa issues register keys only after a signature on its page.', 'masterkasa' ) . '</p>';
			foreach ( $pending as $reg ) {
				echo '<div class="masterkasa-actions masterkasa-actions-center"><span>' . esc_html( (string) $reg->name . ' · ' . (string) $reg->fiscal_number ) . '</span>';
				Page::button( 'masterkasa_register_key_start', __( 'Confirm the register key', 'masterkasa' ), 'secondary', array( 'fiscal_number' => (string) $reg->fiscal_number ) );
				echo '</div>';
			}
		}

		echo '<h3>' . esc_html__( 'Actions', 'masterkasa' ) . '</h3><div class="masterkasa-actions">';
		if ( 'ACCESS_LOST' !== $state['status'] && 'SITE_URL_CHANGED' !== $state['status'] ) {
			Page::button( 'masterkasa_refresh', __( 'Update from Kasa', 'masterkasa' ), 'secondary' );
			Page::button( 'masterkasa_rotate_start', __( 'Update the access key', 'masterkasa' ), 'secondary' );
		}
		if ( 'READY' !== $state['status'] && 'ACCESS_LOST' !== $state['status'] && 'SITE_URL_CHANGED' !== $state['status'] ) {
			Page::button( 'masterkasa_setup_retry', __( 'Retry now', 'masterkasa' ), 'secondary' );
		}
		Page::button( 'masterkasa_connect_start', __( 'Connect again', 'masterkasa' ), 'secondary' );
		if ( 'ACCESS_LOST' !== $state['status'] && 'SITE_URL_CHANGED' !== $state['status'] ) {
			Page::button(
				'masterkasa_disconnect_start',
				__( 'Disconnect from Kasa', 'masterkasa' ),
				'delete',
				array(),
				__( 'Disconnect the site from Kasa? The access keys of the site and its registers will be revoked and open shifts closed. The fiscal archive, the signing key details and the balance stay in Kasa; receipts stay on this site. Kasa will ask you to confirm on its page.', 'masterkasa' )
			);
		}
		echo '</div>';
		echo '<p class="description">' . esc_html__( '“Connect again” opens the Kasa page: choose the same organization to issue new keys for this site, or another one.', 'masterkasa' ) . '</p>';
		self::render_events();
	}

	/**
	 * Connection log (latest events, without API calls).
	 *
	 * @return void
	 */
	private static function render_events() {
		$rows = array();
		foreach ( Events::latest( null, 60 ) as $e ) {
			if ( in_array( $e->event, self::SHOWN_EVENTS, true ) ) {
				$rows[] = $e;
			}
			if ( count( $rows ) >= 10 ) {
				break;
			}
		}
		if ( ! $rows ) {
			return;
		}
		echo '<h3>' . esc_html__( 'Connection history', 'masterkasa' ) . '</h3><table class="widefat striped"><tbody>';
		foreach ( $rows as $e ) {
			echo '<tr><td class="masterkasa-col-date">' . esc_html( Page::date( $e->created_at ) ) . '</td><td>' . esc_html( self::event_label( (string) $e->event ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Event in words.
	 *
	 * @param string $event Name.
	 * @return string
	 */
	private static function event_label( $event ) {
		$labels = array(
			'connect.connected'             => __( 'Connected to Kasa', 'masterkasa' ),
			'connect.reconnected'           => __( 'Connected to Kasa again', 'masterkasa' ),
			'connect.disconnected'          => __( 'Disconnected from Kasa', 'masterkasa' ),
			'connect.local_wipe'            => __( 'Kasa keys removed from this site', 'masterkasa' ),
			'connect.access_lost'           => __( 'Kasa stopped accepting the access key', 'masterkasa' ),
			'connect.site_url_changed'      => __( 'The site address changed', 'masterkasa' ),
			'connect.site_changed'          => __( 'Kasa saved the new site address', 'masterkasa' ),
			'connect.admin_key_issued'      => __( 'New access key issued', 'masterkasa' ),
			'connect.admin_key_revoked'     => __( 'Old access key revoked', 'masterkasa' ),
			'connect.setup_failed'          => __( 'Setup step failed', 'masterkasa' ),
			'register.key_issued'           => __( 'Register key issued', 'masterkasa' ),
			'register.key_confirm_required' => __( 'Register key waits for confirmation', 'masterkasa' ),
			'webhook.registered'            => __( 'Kasa notifications switched on', 'masterkasa' ),
			'webhook.register_failed'       => __( 'Kasa did not accept the notification address', 'masterkasa' ),
			'kep.confirmed'                 => __( 'Action confirmed on the Kasa page', 'masterkasa' ),
		);
		return isset( $labels[ $event ] ) ? $labels[ $event ] : $event;
	}
}
