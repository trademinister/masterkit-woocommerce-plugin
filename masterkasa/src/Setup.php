<?php
/**
 * Setup after connecting, a state machine: CONNECTED → TEST_REGISTER_READY → WEBHOOK_REGISTERED
 * → READY. The organization is created by the Kasa page.
 *
 * Steps: mfa (TOTP of the administrator key) → tenant (is the owner pinned?) → test_register →
 * register_keys (keys of all registers of the organization) → webhook → offer. Every step is
 * idempotent; a repeated run skips what is done. It runs in the Action Scheduler task
 * masterkasa_setup: MFA may wait up to 31 s for a TOTP step, which is not for a browser request.
 *
 * The test register exists only in Kasa (environment: local), the tax service does not see it, and the
 * receipt is printed with a mark saying that it is a test register and the receipt is not fiscal.
 *
 * @package MasterKasa
 */

namespace MasterKasa;

use MasterKasa\Install\Options;
use MasterKasa\Install\Schema;
use MasterKasa\Kasa\KasaException;
use MasterKasa\Kasa\Mfa;

defined( 'ABSPATH' ) || exit;

/*
 * The plugin's own table of registers: WordPress has no API for it. The name is a Schema constant
 * passed through %i.
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * Steps of setting up the organization of the site.
 */
final class Setup {

	/** Tax group of the test register: the letter for "no VAT". */
	const TEST_TAX_GROUPS = array(
		array(
			'letter' => 'Б',
			'name'   => 'Без ПДВ',
			'type'   => 0,
			'prc'    => '0.00',
		),
	);

	/** Order of the states: a step counts as passed if the state is not before it. */
	const ORDER = array( 'CONNECTED', 'TEST_REGISTER_READY', 'WEBHOOK_REGISTERED', 'READY' );

	/**
	 * Action Scheduler task: the steps in order; on an error, a backoff pause and a retry.
	 *
	 * @return void
	 */
	public static function run_job() {
		try {
			self::run();
		} catch ( KasaException $e ) {
			// Recorded in connection.setup_error; the Action Scheduler task is not marked as failed.
			unset( $e );
		}
	}

	/**
	 * All steps in order. An error is recorded in connection.setup_error, the next attempt is scheduled
	 * (backoff 1, 2, 5, 15, 30, 60 minutes, Retry-After for 429) and the error is rethrown.
	 *
	 * @return void
	 * @throws KasaException A step failed.
	 */
	public static function run() {
		$row = Connection::get();
		if ( ! $row ) {
			throw new KasaException( 500, 'CONNECTION_ROW_MISSING', 'connection row missing', 'fix' );
		}
		if ( ! Connection::background_allowed() ) {
			$row = Connection::get();
			throw new KasaException( 409, $row && 'ACCESS_LOST' === $row->setup_status ? 'ACCESS_LOST' : ( Connection::is_connected() ? 'SITE_URL_CHANGED' : 'NOT_CONNECTED' ), 'setup is paused', 'fix' );
		}
		if ( ! Jobs::lock( 'setup', 300 ) ) {
			throw new KasaException( 409, 'BUSY', 'setup is already running', 'wait' );
		}
		Connection::update( array( 'setup_attempts' => (int) $row->setup_attempts + 1 ) );
		try {
			self::ensure_mfa();
			self::refresh_tenant();
			$register = self::ensure_test_register();
			self::advance( 'TEST_REGISTER_READY' );
			self::ensure_register_keys( $register );
			Webhook::ensure();
			self::advance( 'WEBHOOK_REGISTERED' );
			Offer::refresh_quietly();
			self::advance( 'READY' );
			Connection::update(
				array(
					'setup_error'    => null,
					'setup_next_at'  => null,
					'setup_attempts' => 0,
				)
			);
			Jobs::ensure_recurring();
		} catch ( KasaException $e ) {
			self::failed( $e );
			throw $e;
		} finally {
			Jobs::unlock( 'setup' );
		}
	}

	/**
	 * First short step in the browser request after the code exchange: TOTP without waiting for a step.
	 *
	 * @return void
	 */
	public static function run_first_step() {
		try {
			self::ensure_mfa();
		} catch ( KasaException $e ) {
			unset( $e ); // The setup task will repeat the step.
		}
	}

	/**
	 * Move to a state if it is further than the current one (SITE_URL_CHANGED and ACCESS_LOST are not
	 * touched).
	 *
	 * @param string $status State from ORDER.
	 * @return void
	 */
	private static function advance( $status ) {
		$row     = Connection::get();
		$current = $row ? (string) $row->setup_status : 'NONE';
		if ( in_array( $current, array( 'SITE_URL_CHANGED', 'ACCESS_LOST', 'NONE' ), true ) ) {
			return;
		}
		$pos_now = array_search( $current, self::ORDER, true );
		if ( false === $pos_now || array_search( $status, self::ORDER, true ) > $pos_now ) {
			Connection::update( array( 'setup_status' => $status ) );
		}
	}

	/**
	 * Step error: the text, then the next attempt or a stop.
	 *
	 * Network errors and retry/wait are repeated within 24 h of connecting; fix and stop will not be
	 * resolved without the merchant, so the plugin waits for the "Retry now" button. Lost access and an
	 * address change have their own states and are not retried.
	 *
	 * @param KasaException $e Error.
	 * @return void
	 */
	private static function failed( KasaException $e ) {
		$row  = Connection::get();
		$kind = $e->classify();
		if ( ! $row || 'access_lost' === $kind || in_array( $e->error_code, array( 'BUSY', 'SITE_URL_CHANGED', 'ACCESS_LOST' ), true ) ) {
			return;
		}
		if ( 'OFFER_ACCEPT_REQUIRED' === $e->error_code ) {
			Offer::mark_required( is_array( $e->details ) ? $e->details : array() );
		}
		$attempts  = (int) $row->setup_attempts;
		$connected = $row->connected_at ? strtotime( $row->connected_at . ' UTC' ) : time();
		$auto      = in_array( $kind, array( 'network', 'retry', 'wait' ), true ) && ( time() - (int) $connected ) < KasaException::MAX_RETRY_WINDOW;
		$fields    = array( 'setup_error' => mb_substr( $e->merchant_message(), 0, 1000 ) );
		if ( $auto ) {
			$delay                   = $e->next_delay( max( 1, $attempts ) );
			$fields['setup_next_at'] = gmdate( 'Y-m-d H:i:s', time() + $delay );
			Jobs::schedule_setup( $delay );
		} else {
			$fields['setup_next_at'] = null;
			if ( 'CONNECTED' === $row->setup_status ) {
				$fields['setup_status'] = 'FAILED';
			}
		}
		Connection::update( $fields );
		Events::log(
			'connect.setup_failed',
			array(
				'code'          => $e->error_code,
				'action'        => $kind,
				'attempt'       => $attempts,
				'correlationId' => $e->correlation_id,
			)
		);
	}

	/**
	 * TOTP for the administrator key: enabled after every connection (reconnecting resets TOTP in Kasa).
	 *
	 * @return void
	 * @throws KasaException Kasa refused the request.
	 */
	private static function ensure_mfa() {
		$row = Connection::get();
		if ( $row && null !== Crypto::decrypt( $row->totp_secret_cipher ) ) {
			return;
		}
		$key = Connection::admin_key();
		if ( null === $key ) {
			throw new KasaException( 401, 'NOT_CONNECTED', 'not connected', 'fix' );
		}
		try {
			$secret = Mfa::enroll( $key );
		} catch ( KasaException $e ) {
			if ( 'MFA_ALREADY_ENROLLED' === $e->error_code ) {
				// The secret is lost (for example, an old database was restored): only reconnecting gives a new key.
				throw new KasaException( 409, 'MFA_ALREADY_ENROLLED', 'totp secret lost', 'fix' );
			}
			throw $e;
		}
		Connection::update( array( 'totp_secret_cipher' => Crypto::encrypt( $secret ) ) );
	}

	/**
	 * GET /v1/tenant: whether the owner is pinned (owner.pinnedAt) and the organization name. The response
	 * has no email or site address; they come with the code exchange.
	 *
	 * @return void
	 * @throws KasaException Kasa refused the request.
	 */
	public static function refresh_tenant() {
		$res    = Connection::admin_client( false )->get( '/v1/tenant' );
		$fields = array(
			'owner_confirmed' => ! empty( $res['owner']['pinnedAt'] ) ? 1 : 0,
			'api_access'      => isset( $res['apiAccess'] ) && is_string( $res['apiAccess'] ) ? $res['apiAccess'] : 'public',
		);
		if ( empty( $res['cabinet'] ) ) {
			// Company details from the tax service cabinet (Keys\Verification::apply_tenant) are more precise than the organization name.
			$row = Connection::get();
			if ( ! $row || ! $row->cabinet_synced_at ) {
				$fields['company_name'] = isset( $res['name'] ) && is_string( $res['name'] ) ? $res['name'] : null;
			}
		}
		Connection::update( $fields );
		\MasterKasa\Keys\Verification::apply_tenant( $res );
	}

	/**
	 * Row of the test register in the plugin database (created in Kasa if there is none).
	 *
	 * @return object
	 * @throws KasaException Kasa refused the request.
	 */
	private static function ensure_test_register() {
		global $wpdb;
		$table    = Schema::table_name( $wpdb->prefix, 'registers' );
		$settings = get_option( Options::SETTINGS, Options::default_settings() );
		$active   = is_array( $settings ) && ! empty( $settings['active_register_id'] ) ? (int) $settings['active_register_id'] : 0;
		$existing = $active ? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $table, $active ) ) : null;
		$row      = Connection::get();
		// The register is already known for the current connection; after reconnecting (CONNECTED) it is checked against Kasa.
		if ( $existing && 'LOCAL' === $existing->environment && $row && 'CONNECTED' !== $row->setup_status && $row->connected_at && $existing->updated_at >= $row->connected_at ) {
			return $existing;
		}

		$client  = Connection::admin_client();
		$name    = self::shop_name();
		$cashier = function_exists( 'mb_substr' ) ? mb_substr( $name, 0, 128 ) : substr( $name, 0, 128 );
		$body    = array(
			'environment'   => 'local',
			'localNumber'   => '1',
			'tin'           => self::test_tin( (string) Connection::current_site_url() ),
			'orgName'       => $name,
			'pointName'     => 'Інтернет-магазин ' . $name,
			'pointAddress'  => self::point_address(),
			'cashierName'   => $cashier,
			'taxGroups'     => self::TEST_TAX_GROUPS,
			'shiftSettings' => array(
				'autoOpenShift'    => true,
				'autoCloseShiftAt' => '23:45',
			),
		);

		$registrar_id  = null;
		$fiscal_number = null;
		try {
			$res = $client->post(
				'/v1/registrars',
				array(
					'body'            => $body,
					'idempotency_key' => 'masterkasa:test-registrar:' . $row->tenant_id,
					'timeout'         => 60,
				)
			);
			if ( empty( $res['accepted'] ) ) {
				$result        = isset( $res['result'] ) && is_array( $res['result'] ) ? $res['result'] : array();
				$registrar_id  = self::first_string( $result, $res, 'registrarId' );
				$fiscal_number = self::first_string( $result, $res, 'fiscalNumber' );
			}
		} catch ( KasaException $e ) {
			// An organization has one test register: on reconnecting the existing one is used.
			if ( 'LOCAL_REGISTRAR_EXISTS' !== $e->error_code ) {
				throw $e;
			}
			$details       = is_array( $e->details ) ? $e->details : array();
			$registrar_id  = isset( $details['registrarId'] ) ? (string) $details['registrarId'] : null;
			$fiscal_number = isset( $details['fiscalNumber'] ) ? (string) $details['fiscalNumber'] : null;
		}

		if ( ! $registrar_id || ! $fiscal_number ) {
			foreach ( self::kasa_registrars() as $item ) {
				if ( isset( $item['environment'] ) && 'local' === $item['environment'] ) {
					$registrar_id  = (string) $item['id'];
					$fiscal_number = (string) $item['fiscalNumber'];
					break;
				}
			}
		}
		if ( ! $registrar_id || ! $fiscal_number ) {
			throw new KasaException( 502, 'TEST_REGISTER_NOT_FOUND', 'test register not found after creation', 'retry' );
		}

		$now   = gmdate( 'Y-m-d H:i:s' );
		$data  = array(
			'registrar_id'  => $registrar_id,
			'local_number'  => '1',
			'name'          => 'Тестова каса',
			'environment'   => 'LOCAL',
			'source'        => 'APP',
			'status'        => 'READY',
			'connected'     => 1,
			'point_name'    => $body['pointName'],
			'point_address' => $body['pointAddress'],
			'cashier_name'  => $cashier,
			'tax_groups'    => wp_json_encode( self::TEST_TAX_GROUPS ),
			'updated_at'    => $now,
		);
		$found = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE fiscal_number = %s', $table, $fiscal_number ) );
		if ( null === $found ) {
			$data['fiscal_number'] = $fiscal_number;
			$data['created_at']    = $now;
			$wpdb->insert( $table, $data );
			$id = (int) $wpdb->insert_id;
		} else {
			$wpdb->update( $table, $data, array( 'id' => (int) $found ) );
			$id = (int) $found;
		}

		// The test register of this organization becomes active if there is no active one or the active one is a test register.
		if ( is_array( $settings ) && ( ! $existing || 'LOCAL' === $existing->environment ) ) {
			$settings['active_register_id'] = $id;
			update_option( Options::SETTINGS, $settings );
		}
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $table, $id ) );
	}

	/**
	 * Registers of the organization in Kasa.
	 *
	 * @return array<int,array<string,mixed>>
	 * @throws KasaException Kasa refused the request.
	 */
	private static function kasa_registrars() {
		$list = Connection::admin_client( false )->get( '/v1/registrars' );
		$out  = array();
		foreach ( isset( $list['registrars'] ) && is_array( $list['registrars'] ) ? $list['registrars'] : array() as $item ) {
			if ( is_array( $item ) && ! empty( $item['fiscalNumber'] ) ) {
				$out[] = $item;
			}
		}
		return $out;
	}

	/**
	 * Keys of all registers of the organization that have no key on the site (after reconnecting Kasa has
	 * revoked all register keys). If Kasa requires confirmation (the owner is pinned, the policy is
	 * required), the register is marked as needing confirmation of its key, and the key is issued through
	 * the Kasa page from the Connection tab.
	 *
	 * @param object $test Test register (just checked against Kasa).
	 * @return void
	 * @throws KasaException Kasa refused the request.
	 */
	private static function ensure_register_keys( $test ) {
		global $wpdb;
		$table = Schema::table_name( $wpdb->prefix, 'registers' );
		$fns   = array( (string) $test->fiscal_number );
		$local = $wpdb->get_results( $wpdb->prepare( 'SELECT id FROM %i WHERE environment = %s AND status <> %s', $table, 'PRODUCTION', 'CLOSED' ) );
		if ( $local ) {
			foreach ( self::kasa_registrars() as $item ) {
				$fns[] = (string) $item['fiscalNumber'];
			}
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE register_key_cipher IS NULL AND key_confirm_required = %d', $table, 0 ) );
		foreach ( is_array( $rows ) ? $rows : array() as $reg ) {
			if ( ! in_array( (string) $reg->fiscal_number, $fns, true ) ) {
				continue;
			}
			try {
				self::issue_register_key( (string) $reg->fiscal_number, null );
			} catch ( KasaException $e ) {
				if ( 'KEP_CONFIRMATION_REQUIRED' !== $e->error_code ) {
					throw $e;
				}
				$wpdb->update( $table, array( 'key_confirm_required' => 1 ), array( 'id' => (int) $reg->id ) );
				Events::log( 'register.key_confirm_required', array( 'fiscalNumber' => (string) $reg->fiscal_number ) );
			}
		}
	}

	/**
	 * Fields of the issue_registrar_key challenge: the same as the body of POST /v1/registrars/:fn/keys
	 * plus fiscalNumber.
	 *
	 * @param string $fiscal_number Fiscal number.
	 * @return array<string,string>
	 * @throws KasaException The register is not in the plugin database.
	 */
	public static function register_key_params( $fiscal_number ) {
		$reg = self::register_row( $fiscal_number );
		$p   = array(
			'fiscalNumber' => (string) $reg->fiscal_number,
			'label'        => Lifecycle::KEY_LABEL,
		);
		if ( ! empty( $reg->cashier_name ) ) {
			$p['cashierName'] = mb_substr( (string) $reg->cashier_name, 0, 128 );
		}
		return $p;
	}

	/**
	 * Register row by fiscal number.
	 *
	 * @param string $fiscal_number Fiscal number.
	 * @return object
	 * @throws KasaException No such register.
	 */
	private static function register_row( $fiscal_number ) {
		global $wpdb;
		$reg = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE fiscal_number = %s', Schema::table_name( $wpdb->prefix, 'registers' ), (string) $fiscal_number ) );
		if ( ! $reg ) {
			throw new KasaException( 404, 'REGISTRAR_NOT_FOUND', 'register not found', 'fix' );
		}
		return $reg;
	}

	/**
	 * Register key (the operator role): receipts are sent only with it. Issuing it requires fresh MFA and,
	 * once the owner is pinned, also an issue_registrar_key confirmation.
	 *
	 * Kasa does not read Idempotency-Key in POST /v1/registrars/:fn/keys: a repeat creates a second
	 * operator. Hence the lock for the duration of the request and, after a lost response, a check of GET
	 * /v1/registrars/:fn/keys and revocation of the orphan keys of this site (whose secret never arrived).
	 *
	 * @param string                    $fiscal_number Fiscal number.
	 * @param array<string,string>|null $kep           { challengeId } or null.
	 * @return void
	 * @throws KasaException Kasa refused the request or a key is already being issued.
	 */
	public static function issue_register_key( $fiscal_number, $kep ) {
		global $wpdb;
		$table  = Schema::table_name( $wpdb->prefix, 'registers' );
		$reg    = self::register_row( $fiscal_number );
		$params = self::register_key_params( $fiscal_number );
		$lock   = 'regkey_' . preg_replace( '/[^0-9A-Za-z]/', '', (string) $fiscal_number );
		if ( ! Jobs::lock( $lock, 120 ) ) {
			throw new KasaException( 409, 'BUSY', 'register key is being issued', 'wait' );
		}
		try {
			if ( 'REGISTER_KEY_LOST' === (string) $reg->last_error ) {
				self::revoke_orphan_register_keys( (string) $reg->fiscal_number, (string) $reg->register_key_id );
			}
			$body = array( 'label' => $params['label'] );
			if ( isset( $params['cashierName'] ) ) {
				$body['cashierName'] = $params['cashierName'];
			}
			if ( $kep ) {
				$body['kep'] = $kep;
			}
			try {
				$res = Connection::admin_client()->post( '/v1/registrars/' . rawurlencode( (string) $reg->fiscal_number ) . '/keys', array( 'body' => $body ) );
			} catch ( KasaException $e ) {
				if ( 'network' === $e->classify() ) {
					// The response may have been lost after issuing: the next attempt revokes the orphan first.
					$wpdb->update( $table, array( 'last_error' => 'REGISTER_KEY_LOST' ), array( 'id' => (int) $reg->id ) );
				}
				throw $e;
			}
			if ( empty( $res['apiKey'] ) ) {
				throw new KasaException( 502, 'REGISTER_KEY_MISSING', 'no register key', 'retry' );
			}
			$wpdb->update(
				$table,
				array(
					'register_key_cipher'     => Crypto::encrypt( (string) $res['apiKey'] ),
					'register_key_id'         => isset( $res['keyId'] ) ? (string) $res['keyId'] : null,
					'register_key_expires_at' => ! empty( $res['expiresAt'] ) ? gmdate( 'Y-m-d H:i:s', (int) strtotime( (string) $res['expiresAt'] ) ) : null,
					'key_confirm_required'    => 0,
					'last_error'              => null,
					'updated_at'              => gmdate( 'Y-m-d H:i:s' ),
				),
				array( 'id' => (int) $reg->id )
			);
			Events::log(
				'register.key_issued',
				array(
					'fiscalNumber' => (string) $reg->fiscal_number,
					'keyId'        => isset( $res['keyId'] ) ? (string) $res['keyId'] : null,
				)
			);
		} finally {
			Jobs::unlock( $lock );
		}
	}

	/**
	 * Revoke register operators with the plugin label whose secret did not reach the site (their key is
	 * not ours). Errors do not prevent issuing: once the owner is pinned, revocation requires
	 * confirmation.
	 *
	 * @param string $fiscal_number Fiscal number.
	 * @param string $own_key_id    The keyId of the key stored on this site.
	 * @return void
	 */
	private static function revoke_orphan_register_keys( $fiscal_number, $own_key_id ) {
		try {
			$list = Connection::admin_client( false )->get( '/v1/registrars/' . rawurlencode( $fiscal_number ) . '/keys' );
			foreach ( isset( $list['keys'] ) && is_array( $list['keys'] ) ? $list['keys'] : array() as $p ) {
				if ( ! is_array( $p ) || ! empty( $p['revokedAt'] ) ) {
					continue;
				}
				foreach ( isset( $p['keys'] ) && is_array( $p['keys'] ) ? $p['keys'] : array() as $k ) {
					if ( is_array( $k ) && empty( $k['revokedAt'] ) && Lifecycle::KEY_LABEL === ( isset( $k['label'] ) ? $k['label'] : '' ) && ( isset( $k['keyId'] ) ? $k['keyId'] : '' ) !== $own_key_id ) {
						Connection::admin_client()->post( '/v1/principals/' . rawurlencode( (string) $p['principalId'] ) . '/revoke', array( 'body' => array( 'reason' => 'lost register key of the WooCommerce plugin' ) ) );
						Events::log( 'register.orphan_revoked', array( 'fiscalNumber' => $fiscal_number ) );
						break;
					}
				}
			}
		} catch ( KasaException $e ) {
			Events::log(
				'register.orphan_revoke_failed',
				array(
					'fiscalNumber' => $fiscal_number,
					'code'         => $e->error_code,
				)
			);
		}
	}

	/**
	 * Placeholder tax number of the test register, different for every site: Kasa builds the test register
	 * number from it, and that number is unique across the whole installation. It is derived
	 * deterministically from the site address, so reconnecting gets the same number. Ten digits.
	 *
	 * @param string $site Site address.
	 * @return string
	 */
	public static function test_tin( $site ) {
		$n = hexdec( substr( hash( 'sha256', 'masterkasa-test-tin:' . $site ), 0, 15 ) );
		return (string) ( (int) fmod( (float) $n, 9000000000.0 ) + 1000000000 );
	}

	/**
	 * Store name for the register and the receipt.
	 *
	 * @return string
	 */
	public static function shop_name() {
		$name = trim( wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) );
		if ( '' === $name ) {
			$name = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		}
		return function_exists( 'mb_substr' ) ? mb_substr( $name, 0, 200 ) : substr( $name, 0, 200 );
	}

	/**
	 * Point of sale address: the store address from the WooCommerce settings or the site address.
	 *
	 * @return string
	 */
	public static function point_address() {
		$parts   = array_filter(
			array(
				trim( (string) get_option( 'woocommerce_store_address', '' ) ),
				trim( (string) get_option( 'woocommerce_store_city', '' ) ),
			)
		);
		$address = implode( ', ', $parts );
		if ( '' === $address || ! preg_match( '/\d/', $address ) ) {
			$address = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		}
		return function_exists( 'mb_substr' ) ? mb_substr( $address, 0, 256 ) : substr( $address, 0, 256 );
	}

	/**
	 * First non-empty string value of a key in two arrays.
	 *
	 * @param array<string,mixed> $a First array.
	 * @param array<string,mixed> $b Second array.
	 * @param string              $key Key.
	 * @return string|null
	 */
	private static function first_string( array $a, array $b, $key ) {
		foreach ( array( $a, $b ) as $src ) {
			if ( isset( $src[ $key ] ) && is_scalar( $src[ $key ] ) && '' !== (string) $src[ $key ] ) {
				return (string) $src[ $key ];
			}
		}
		return null;
	}
}
