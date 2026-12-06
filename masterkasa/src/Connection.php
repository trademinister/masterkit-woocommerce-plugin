<?php
/**
 * Connection of the site to Kasa: the row with id = 1 in the masterkasa_connection table.
 *
 * Also here: the binding to the site address (SITE_URL_CHANGED), the "access lost" state (ACCESS_LOST)
 * and the local wiping of keys.
 *
 * @package MasterKasa
 */

namespace MasterKasa;

use MasterKasa\Install\Options;
use MasterKasa\Install\Schema;
use MasterKasa\Kasa\Client;
use MasterKasa\Kasa\KasaException;
use MasterKasa\Kasa\Mfa;

defined( 'ABSPATH' ) || exit;

/*
 * The plugin's own table: WordPress has no API for it. The name is a Schema constant passed through
 * %i.
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * Reading and writing the connection state.
 */
final class Connection {

	/** Lifetime of the Kasa access key in days (the Kasa default). */
	const KEY_TTL_DAYS = 365;

	/** How many days before the key expires the warning is shown. */
	const KEY_WARN_DAYS = 30;

	/**
	 * Subscribe to the client's signal about lost access.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'masterkasa_access_lost', array( __CLASS__, 'mark_access_lost' ) );
	}

	/**
	 * Table name.
	 *
	 * @return string
	 */
	private static function table() {
		global $wpdb;
		return Schema::table_name( $wpdb->prefix, 'connection' );
	}

	/**
	 * Connection row.
	 *
	 * @return object|null
	 */
	public static function get() {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table(), 1 ) );
		return is_object( $row ) ? $row : null;
	}

	/**
	 * Update fields (the others are not touched).
	 *
	 * @param array<string,mixed> $fields Column => value.
	 * @return void
	 */
	public static function update( array $fields ) {
		global $wpdb;
		$fields['updated_at'] = gmdate( 'Y-m-d H:i:s' );
		$wpdb->update( self::table(), $fields, array( 'id' => 1 ) );
	}

	/**
	 * Administrator key of the organization (decrypted) or null.
	 *
	 * @return string|null
	 */
	public static function admin_key() {
		$row = self::get();
		return $row ? Crypto::decrypt( $row->admin_api_key_cipher ) : null;
	}

	/**
	 * The site is connected: the administrator key exists and can be decrypted.
	 *
	 * @return bool
	 */
	public static function is_connected() {
		return null !== self::admin_key();
	}

	/**
	 * The administrator key is stored but cannot be decrypted (AUTH_KEY/SECURE_AUTH_KEY changed and there
	 * is no MASTERKASA_KEY).
	 *
	 * @return bool
	 */
	public static function key_unreadable() {
		$row = self::get();
		return $row && ! empty( $row->admin_api_key_cipher ) && null === Crypto::decrypt( $row->admin_api_key_cipher );
	}

	/**
	 * Client with the administrator key; mutating requests carry x-mfa-token.
	 *
	 * @param bool $with_mfa False for no MFA (KEP challenge, reads): MFA, which may wait for a TOTP step, is not needed there.
	 * @return Client
	 * @throws KasaException The site is not connected.
	 */
	public static function admin_client( $with_mfa = true ) {
		$key = self::admin_key();
		if ( null === $key ) {
			throw new KasaException( 401, 'NOT_CONNECTED', 'The site is not connected to Kasa', 'fix' );
		}
		$mfa = $with_mfa
			? static function ( $force ) use ( $key ) {
				return Mfa::token( $key, (bool) $force );
			}
			: null;
		return new Client( $key, $mfa, 'admin' );
	}

	/**
	 * New connection: Kasa has revoked the previous keys, so their traces are erased.
	 *
	 * @param array<string,mixed> $fields Data from the code exchange.
	 * @return void
	 */
	public static function replace( array $fields ) {
		self::wipe_register_keys();
		self::update(
			array_merge(
				array(
					'totp_secret_cipher'         => null,
					'mfa_token_cipher'           => null,
					'mfa_token_expires_at'       => null,
					'admin_principal_id'         => null,
					'kasa_webhook_id'            => null,
					'kasa_webhook_secret_cipher' => null,
					'setup_error'                => null,
					'setup_attempts'             => 0,
					'setup_next_at'              => null,
				),
				$fields
			)
		);
		/**
		 * The connection was reset (new connection or local disconnection): modules erase the data of the
		 * previous organization.
		 *
		 * @since 0.8.0
		 * @param string $reason connect | disconnected | copy.
		 */
		do_action( 'masterkasa_connection_reset', 'connect' );
	}

	/**
	 * Erase the register keys (Kasa revoked them after reconnecting).
	 *
	 * @return void
	 */
	private static function wipe_register_keys() {
		global $wpdb;
		$registers = Schema::table_name( $wpdb->prefix, 'registers' );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET register_key_cipher = NULL, register_key_id = NULL, register_key_expires_at = NULL, key_confirm_required = 0', $registers ) );
	}

	/**
	 * Local disconnection: erase the administrator key, TOTP, MFA, register keys and the webhook secret,
	 * and unschedule the plugin tasks. Receipts and the log stay. Nothing is called in Kasa.
	 *
	 * @param string $reason Reason for the log: disconnected | copy.
	 * @return void
	 */
	public static function wipe_local( $reason ) {
		self::wipe_register_keys();
		self::update(
			array(
				'admin_api_key_cipher'       => null,
				'admin_key_expires_at'       => null,
				'admin_principal_id'         => null,
				'totp_secret_cipher'         => null,
				'mfa_token_cipher'           => null,
				'mfa_token_expires_at'       => null,
				'kasa_webhook_id'            => null,
				'kasa_webhook_secret_cipher' => null,
				'setup_status'               => 'NONE',
				'setup_error'                => null,
				'setup_attempts'             => 0,
				'setup_next_at'              => null,
			)
		);
		delete_option( Options::OFFER );
		Jobs::unschedule_all();
		Events::log( 'connect.local_wipe', array( 'reason' => (string) $reason ) );
		/**
		 * The connection was reset (new connection or local disconnection): modules erase the data of the
		 * previous organization.
		 *
		 * @since 0.8.0
		 * @param string $reason connect | disconnected | copy.
		 */
		do_action( 'masterkasa_connection_reset', (string) $reason );
	}

	/**
	 * Kasa rejected the administrator key (403 SOURCE_NOT_ALLOWED or 401): background calls with this key
	 * stop until the merchant connects again.
	 *
	 * @param mixed $e Error (KasaException) from the masterkasa_access_lost action.
	 * @return void
	 */
	public static function mark_access_lost( $e ) {
		$row = self::get();
		if ( ! $row || 'ACCESS_LOST' === $row->setup_status || empty( $row->admin_api_key_cipher ) ) {
			return;
		}
		self::update(
			array(
				'setup_status'  => 'ACCESS_LOST',
				'setup_error'   => null,
				'setup_next_at' => null,
			)
		);
		Events::log(
			'connect.access_lost',
			array(
				'code'          => $e instanceof KasaException ? $e->error_code : '',
				'status'        => $e instanceof KasaException ? $e->status : 0,
				'correlationId' => $e instanceof KasaException ? $e->correlation_id : null,
			)
		);
	}

	/**
	 * Normalize an address the way Kasa does: origin + path without trailing slashes; https, or http for
	 * loopback; no login, password or "#". Otherwise null.
	 *
	 * @param mixed $url URL.
	 * @return string|null
	 */
	public static function normalize_site_url( $url ) {
		if ( ! is_string( $url ) || '' === $url || strlen( $url ) > 2048 ) {
			return null;
		}
		$p = wp_parse_url( $url );
		if ( ! is_array( $p ) || empty( $p['scheme'] ) || empty( $p['host'] ) ) {
			return null;
		}
		$scheme = strtolower( $p['scheme'] );
		$host   = strtolower( $p['host'] );
		if ( ( 'https' !== $scheme && 'http' !== $scheme ) || isset( $p['user'] ) || isset( $p['pass'] ) || false !== strpos( $url, '#' ) ) {
			return null;
		}
		if ( 'https' !== $scheme && ! self::is_loopback_host( $host ) ) {
			return null;
		}
		$port = '';
		if ( isset( $p['port'] ) && ! ( ( 'https' === $scheme && 443 === (int) $p['port'] ) || ( 'http' === $scheme && 80 === (int) $p['port'] ) ) ) {
			$port = ':' . (int) $p['port'];
		}
		$path = isset( $p['path'] ) ? rtrim( $p['path'], '/' ) : '';
		return $scheme . '://' . $host . $port . $path;
	}

	/**
	 * Loopback host, by the same rules as in Kasa.
	 *
	 * @param string $host Host.
	 * @return bool
	 */
	public static function is_loopback_host( $host ) {
		$h = strtolower( (string) $host );
		return in_array( $h, array( 'localhost', '127.0.0.1', '[::1]', '::1' ), true ) || '.localhost' === substr( $h, -10 );
	}

	/**
	 * Address of this site in normalized form.
	 *
	 * @return string|null
	 */
	public static function current_site_url() {
		return self::normalize_site_url( home_url() );
	}

	/**
	 * The site address matches the address of the connection.
	 *
	 * @param object|null $row Connection row.
	 * @return bool
	 */
	public static function site_matches( $row = null ) {
		$row = $row ? $row : self::get();
		if ( ! $row || empty( $row->site_url ) ) {
			return true;
		}
		$stored = self::normalize_site_url( (string) $row->site_url );
		return null !== $stored && self::current_site_url() === $stored;
	}

	/**
	 * Check before every task that uses the plugin keys: connected, access not lost, address matches. An
	 * address mismatch moves the connection to SITE_URL_CHANGED.
	 *
	 * @return bool Whether Kasa may be called.
	 */
	public static function background_allowed() {
		$row = self::get();
		if ( ! $row || null === Crypto::decrypt( $row->admin_api_key_cipher ) ) {
			return false;
		}
		if ( 'ACCESS_LOST' === $row->setup_status ) {
			return false;
		}
		if ( ! self::site_matches( $row ) ) {
			if ( 'SITE_URL_CHANGED' !== $row->setup_status ) {
				self::update( array( 'setup_status' => 'SITE_URL_CHANGED' ) );
				Events::log(
					'connect.site_url_changed',
					array(
						'stored'  => (string) $row->site_url,
						'current' => (string) self::current_site_url(),
					)
				);
			}
			return false;
		}
		if ( 'SITE_URL_CHANGED' === $row->setup_status ) {
			// The address was restored: continue the setup from where it was.
			self::update( array( 'setup_status' => 'CONNECTED' ) );
			Jobs::schedule_setup( 0 );
		}
		return true;
	}

	/**
	 * Days until the administrator key expires; null if the date is unknown.
	 *
	 * @param object|null $row Connection row.
	 * @return int|null
	 */
	public static function key_days_left( $row = null ) {
		$row = $row ? $row : self::get();
		if ( ! $row || empty( $row->admin_key_expires_at ) ) {
			return null;
		}
		$ts = strtotime( $row->admin_key_expires_at . ' UTC' );
		return false === $ts ? null : (int) floor( ( $ts - time() ) / DAY_IN_SECONDS );
	}
}
