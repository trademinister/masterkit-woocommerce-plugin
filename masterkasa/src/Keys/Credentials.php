<?php
/**
 * DepositSign key of the organization: connecting and replacing the token only on the Kasa page (for
 * an organization of a site POST /v1/credentials* answers 409 CREDENTIAL_PAGE_REQUIRED), freezing,
 * unfreezing, disconnecting the signature, a duplicate certificate. The DepositSign token and password
 * never reach the site at all.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Keys;

use MasterKasa\Connection;
use MasterKasa\Events;
use MasterKasa\Kasa\KasaException;
use MasterKasa\Kep\Confirm;
use MasterKasa\Registers\Registry;
use MasterKasa\Registers\Shifts;
use MasterKasa\Setup;
use MasterKasa\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Signing credentials.
 */
final class Credentials {

	/** Code in last_error of the key's registers after the signature is disconnected. */
	const DISCONNECTED_ERROR = 'CREDENTIAL_DISCONNECTED';

	/**
	 * Kasa status → plugin status.
	 *
	 * @param string $status Kasa status.
	 * @return string
	 */
	public static function map_status( $status ) {
		switch ( (string) $status ) {
			case 'active':
				return 'ACTIVE';
			case 'frozen':
				return 'FROZEN';
			case 'deleted':
			case 'tombstoned':
				return 'DELETED';
		}
		return 'ERROR';
	}

	/**
	 * Full name from the certificate (a string in old versions of Kasa, an object in new ones).
	 *
	 * @param array<string,mixed> $cert The certificate from Kasa.
	 * @return string|null
	 */
	public static function subject_name( array $cert ) {
		$subject = isset( $cert['subject'] ) ? $cert['subject'] : null;
		if ( is_string( $subject ) ) {
			return '' !== $subject ? $subject : null;
		}
		foreach ( array( isset( $cert['fullName'] ) ? $cert['fullName'] : null, is_array( $subject ) && isset( $subject['fullName'] ) ? $subject['fullName'] : null, is_array( $subject ) && isset( $subject['commonName'] ) ? $subject['commonName'] : null ) as $v ) {
			if ( is_string( $v ) && '' !== $v ) {
				return $v;
			}
		}
		return null;
	}

	/**
	 * EDRPOU or DRFO (tax ID) from the certificate.
	 *
	 * @param array<string,mixed> $cert The certificate from Kasa.
	 * @return string|null
	 */
	public static function subject_tax_id( array $cert ) {
		$subject = isset( $cert['subject'] ) && is_array( $cert['subject'] ) ? $cert['subject'] : array();
		foreach ( array( 'edrpou', 'drfo' ) as $k ) {
			foreach ( array( $cert, $subject ) as $src ) {
				if ( isset( $src[ $k ] ) && is_string( $src[ $k ] ) && '' !== $src[ $k ] ) {
					return $src[ $k ];
				}
			}
		}
		return null;
	}

	/**
	 * Credential name chosen before the KEP challenge: main if it is free, otherwise key-N-<base36>. GET
	 * /v1/credentials also returns deleted ones, and the UNIQUE constraint in Kasa covers them too.
	 *
	 * @param string[] $taken Names already taken.
	 * @param int|null $now   Time (for tests).
	 * @return string
	 */
	public static function next_ref( array $taken, $now = null ) {
		if ( ! in_array( 'main', $taken, true ) ) {
			return 'main';
		}
		$n = count( $taken ) + 1;
		do {
			$ref = 'key-' . $n . '-' . base_convert( (string) ( null === $now ? time() : (int) $now ), 10, 36 );
			++$n;
		} while ( in_array( $ref, $taken, true ) );
		return $ref;
	}

	/**
	 * Return from the credential page: connected | rotated | null.
	 *
	 * @param array<string,string> $query Query parameters of the return URL.
	 * @return string|null
	 */
	public static function return_kind( array $query ) {
		$v = isset( $query['credential'] ) ? (string) $query['credential'] : '';
		return in_array( $v, array( 'connected', 'rotated' ), true ) ? $v : null;
	}

	/**
	 * Plugin keys.
	 *
	 * @param bool $with_deleted Include deleted ones.
	 * @return array<int,object>
	 */
	public static function all( $with_deleted = false ) {
		global $wpdb;
		$rows = $with_deleted
			? $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY created_at, id', Store::t( 'credentials' ) ) )
			: $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE status <> %s ORDER BY created_at, id', Store::t( 'credentials' ), 'DELETED' ) );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Active keys.
	 *
	 * @return array<int,object>
	 */
	public static function active() {
		return array_values(
			array_filter(
				self::all(),
				static function ( $c ) {
					return 'ACTIVE' === $c->status;
				}
			)
		);
	}

	/**
	 * Key by name.
	 *
	 * @param string $ref credentialRef.
	 * @return object|null
	 */
	public static function get( $ref ) {
		return Store::by( 'credentials', 'credential_ref', (string) $ref );
	}

	/**
	 * Save a key from the GET /v1/credentials response.
	 *
	 * @param array<string,mixed> $c Kasa key.
	 * @return void
	 */
	public static function upsert_from_kasa( array $c ) {
		if ( empty( $c['credentialRef'] ) ) {
			return;
		}
		$cert   = isset( $c['certificate'] ) && is_array( $c['certificate'] ) ? $c['certificate'] : array();
		$fields = array(
			'provider'    => isset( $c['provider'] ) ? (string) $c['provider'] : 'depositsign',
			'key_kind'    => isset( $c['keyKind'] ) && is_string( $c['keyKind'] ) ? $c['keyKind'] : null,
			'fingerprint' => isset( $cert['fingerprint'] ) && is_string( $cert['fingerprint'] ) ? substr( $cert['fingerprint'], 0, 128 ) : null,
			'status'      => self::map_status( isset( $c['status'] ) ? (string) $c['status'] : '' ),
		);
		$name   = self::subject_name( $cert );
		if ( null !== $name ) {
			$fields['full_name'] = $name;
		}
		$tax = self::subject_tax_id( $cert );
		if ( null !== $tax ) {
			$fields['owner_tax_id'] = substr( $tax, 0, 16 );
		}
		$until = Store::dt( isset( $cert['notAfter'] ) ? $cert['notAfter'] : null );
		if ( null !== $until ) {
			$fields['not_after'] = $until;
		}
		$row = self::get( (string) $c['credentialRef'] );
		if ( $row ) {
			Store::update( 'credentials', (int) $row->id, $fields );
		} else {
			Store::insert( 'credentials', $fields + array( 'credential_ref' => substr( (string) $c['credentialRef'], 0, 191 ) ) );
		}
	}

	/**
	 * "Connect a DepositSign key": a connect_credential challenge and a redirect to the Kasa page. The first
	 * key pins the owner and accepts the offer with the same signature.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return array{url?:string}
	 * @throws KasaException Kasa refused the request.
	 */
	public static function start_connect( $user_id ) {
		$list  = Connection::admin_client( false )->get( '/v1/credentials' );
		$taken = array();
		foreach ( isset( $list['credentials'] ) && is_array( $list['credentials'] ) ? $list['credentials'] : array() as $c ) {
			if ( is_array( $c ) && isset( $c['credentialRef'] ) ) {
				$taken[] = (string) $c['credentialRef'];
			}
		}
		foreach ( self::all( true ) as $c ) {
			$taken[] = (string) $c->credential_ref;
		}
		$ref = self::next_ref( array_values( array_unique( $taken ) ) );
		return Confirm::start(
			$user_id,
			'connect_credential',
			array(
				'credentialRef' => $ref,
				'provider'      => 'depositsign',
			),
			'credential',
			null,
			array( 'credentialRef' => $ref )
		);
	}

	/**
	 * "Replace token": a rotate_credential challenge and the Kasa page.
	 *
	 * @param int    $user_id WordPress user ID.
	 * @param string $ref     credentialRef.
	 * @return array{url?:string}
	 * @throws KasaException Kasa refused the request.
	 */
	public static function start_rotate( $user_id, $ref ) {
		if ( ! self::get( $ref ) ) {
			throw new KasaException( 404, 'CREDENTIAL_NOT_FOUND', 'credential not found', 'fix' );
		}
		return Confirm::start( $user_id, 'rotate_credential', array( 'credentialRef' => (string) $ref ), 'credential', null, array( 'credentialRef' => (string) $ref ) );
	}

	/**
	 * Return from the credential page: the page has already performed the action. Refresh the owner and
	 * the registry and check the key; on replacement also reset the signing error.
	 *
	 * @param array<string,mixed> $pending Redirect data (extra.credentialRef).
	 * @param string              $kind    connected | rotated.
	 * @return array{message:string,tab:string}
	 */
	public static function after_return( array $pending, $kind ) {
		$ref = isset( $pending['extra']['credentialRef'] ) ? (string) $pending['extra']['credentialRef'] : '';
		foreach ( array( array( Setup::class, 'refresh_tenant' ), array( Registry::class, 'refresh' ) ) as $step ) {
			try {
				call_user_func( $step );
			} catch ( KasaException $e ) {
				Events::log( 'credential.refresh_failed', array( 'code' => $e->error_code ) );
			}
		}
		$row = self::get( $ref );
		if ( $row && 'rotated' === $kind ) {
			Store::update(
				'credentials',
				(int) $row->id,
				array(
					'status'          => 'ACTIVE',
					'sign_error_code' => null,
					'sign_error_at'   => null,
					'dps_checked_at'  => '1970-01-01 00:00:00',
				)
			);
		}
		Events::log(
			'connected' === $kind ? 'credential.connected' : 'credential.rotated',
			array(
				'credentialRef' => $ref,
				'provider'      => 'depositsign',
			)
		);
		if ( $row ) {
			Verification::verify( $ref );
		}
		return array(
			'message' => 'connected' === $kind ? __( 'Key connected', 'masterkasa' ) : __( 'Token replaced', 'masterkasa' ),
			'tab'     => 'keys',
		);
	}

	/**
	 * Another active key with the same certificate.
	 *
	 * @param string $ref The credentialRef of the new key.
	 * @return object|null
	 */
	public static function twin_of( $ref ) {
		$me = self::get( $ref );
		if ( ! $me || ! $me->fingerprint ) {
			return null;
		}
		foreach ( self::active() as $c ) {
			if ( $c->credential_ref !== $me->credential_ref && $c->fingerprint === $me->fingerprint ) {
				return $c;
			}
		}
		return null;
	}

	/**
	 * Freeze (no MFA, an "emergency brake") or unfreeze (MFA). KEP is not needed.
	 *
	 * @param string $ref    credentialRef.
	 * @param bool   $frozen Whether to freeze.
	 * @return void
	 * @throws KasaException Kasa refused the request.
	 */
	public static function set_frozen( $ref, $frozen ) {
		$row = self::get( $ref );
		if ( ! $row ) {
			throw new KasaException( 404, 'CREDENTIAL_NOT_FOUND', 'credential not found', 'fix' );
		}
		Connection::admin_client( ! $frozen )->post(
			'/v1/credentials/' . rawurlencode( $ref ) . '/' . ( $frozen ? 'freeze' : 'unfreeze' ),
			array(
				'body'            => new \stdClass(),
				'idempotency_key' => 'credential-' . ( $frozen ? 'freeze' : 'unfreeze' ) . ':' . $ref . ':' . time(),
			)
		);
		Store::update( 'credentials', (int) $row->id, array( 'status' => $frozen ? 'FROZEN' : 'ACTIVE' ) );
		Events::log(
			'credential.changed',
			array(
				'credentialRef' => $ref,
				'frozen'        => (bool) $frozen,
			)
		);
	}

	/**
	 * "Disconnect signing": close the shifts of this key's registers, then DELETE (MFA, no KEP). 409
	 * CREDENTIAL_IN_USE (a shift is still closing) reaches the merchant, the status does not change.
	 *
	 * @param string $ref         credentialRef.
	 * @param bool   $close_shift Whether to close shifts (a duplicate key does not sign for registers, so it is not needed there).
	 * @return string[] Fiscal numbers of the registers of the key.
	 * @throws KasaException Kasa refused the request.
	 */
	public static function disconnect( $ref, $close_shift = true ) {
		global $wpdb;
		$row = self::get( $ref );
		if ( ! $row ) {
			throw new KasaException( 404, 'CREDENTIAL_NOT_FOUND', 'credential not found', 'fix' );
		}
		$regs = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE credential_ref = %s AND environment = %s', Store::t( 'registers' ), $ref, 'PRODUCTION' ) );
		$regs = is_array( $regs ) ? $regs : array();
		if ( $close_shift ) {
			foreach ( $regs as $reg ) {
				if ( in_array( $reg->status, array( 'READY', 'BLOCKED' ), true ) && $reg->registrar_id ) {
					try {
						Shifts::close_for_disconnect( $reg );
					} catch ( KasaException $e ) {
						Events::log(
							'register.shift_close_failed',
							array(
								'fiscalNumber' => (string) $reg->fiscal_number,
								'code'         => $e->error_code,
							)
						);
					}
				}
			}
		}
		Connection::admin_client()->delete( '/v1/credentials/' . rawurlencode( $ref ), array( 'idempotency_key' => 'credential-delete:' . $ref . ':' . time() ) );
		Store::update( 'credentials', (int) $row->id, array( 'status' => 'DELETED' ) );
		$numbers = array();
		foreach ( $regs as $reg ) {
			Store::update( 'registers', (int) $reg->id, array( 'last_error' => self::DISCONNECTED_ERROR ) );
			$numbers[] = (string) $reg->fiscal_number;
		}
		Events::log(
			'credential.disconnected',
			array(
				'credentialRef' => $ref,
				'registers'     => $numbers,
			)
		);
		return $numbers;
	}

	/**
	 * DepositSign signing error (DS_*) on a receipt: mark the key, which shows the invalid token
	 * banner.
	 *
	 * @param string $ref  credentialRef.
	 * @param string $code Error code.
	 * @return void
	 */
	public static function mark_sign_error( $ref, $code ) {
		$row = self::get( $ref );
		if ( $row && Verification::is_refusal( $code ) && $row->sign_error_code !== $code ) {
			Store::update(
				'credentials',
				(int) $row->id,
				array(
					'sign_error_code' => substr( (string) $code, 0, 64 ),
					'sign_error_at'   => Store::now(),
				)
			);
			Events::log(
				'credential.sign_error',
				array(
					'credentialRef' => $ref,
					'code'          => $code,
				)
			);
		}
	}

	/**
	 * Whether any key has a signing error (banner on the Overview and Keys tabs).
	 *
	 * @return bool
	 */
	public static function has_sign_error() {
		foreach ( self::all() as $c ) {
			if ( $c->sign_error_code ) {
				return true;
			}
		}
		return false;
	}
}
