<?php
/**
 * Registry of cash registers and trade points: a copy of what Kasa knows (the DPS cabinet and the connected
 * registers), connecting a fiscal register, the active register, changing the signer, closing a register and a point.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Registers;

use MasterKasa\Connection;
use MasterKasa\Events;
use MasterKasa\Kasa\KasaException;
use MasterKasa\Keys\Credentials;
use MasterKasa\Keys\Verification;
use MasterKasa\Offer;
use MasterKasa\Settings\Settings;
use MasterKasa\Settings\TaxLetters;
use MasterKasa\Setup;
use MasterKasa\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Cash registers.
 */
final class Registry {

	/** Connection retry after 5-PRRO: the DPS fiscal server opens access with a delay of up to 1–1.5 h. */
	const CONNECT_RETRY = 600;
	/** No more attempts than this (2 hours). */
	const CONNECT_MAX_ATTEMPTS = 12;
	/** Rejections that a retry will not fix. */
	const CONNECT_PERMANENT = array( 'REGISTRAR_OWNED_BY_OTHER_TENANT', 'REGISTRAR_TIN_IMMUTABLE', 'REGISTRAR_SIGNER_CHANGE_REQUIRED', 'CREDENTIAL_INACTIVE' );
	/** Not a VAT payer. */
	const NON_VAT_GROUPS = array(
		array(
			'letter' => 'Б',
			'name'   => 'Без ПДВ',
			'type'   => 0,
			'prc'    => '0.00',
		),
	);
	/** VAT payer, 20%. */
	const VAT_GROUPS = array(
		array(
			'letter' => 'А',
			'name'   => 'ПДВ 20%',
			'type'   => 0,
			'prc'    => '20.00',
		),
		array(
			'letter' => 'Б',
			'name'   => 'Без ПДВ',
			'type'   => 0,
			'prc'    => '0.00',
		),
	);

	/**
	 * Groups from the Kasa response; null if it is not an array ("do not touch our copy").
	 *
	 * @param mixed $value taxGroups.
	 * @return array<int,array{letter:string,name:string,type:int,prc:string}>|null
	 */
	public static function tax_groups_from_kasa( $value ) {
		if ( ! is_array( $value ) ) {
			return null;
		}
		$out = array();
		foreach ( $value as $g ) {
			if ( is_array( $g ) && isset( $g['letter'], $g['name'], $g['type'], $g['prc'] ) && is_string( $g['letter'] ) && 1 === mb_strlen( $g['letter'] ) && is_string( $g['name'] ) && in_array( (int) $g['type'], array( 0, 1, 2 ), true ) && is_string( $g['prc'] ) ) {
				$out[] = array(
					'letter' => $g['letter'],
					'name'   => $g['name'],
					'type'   => (int) $g['type'],
					'prc'    => $g['prc'],
				);
			}
		}
		return $out;
	}

	/**
	 * Kasa register status → plugin status.
	 *
	 * @param string $status Status.
	 * @return string
	 */
	public static function map_registrar_status( $status ) {
		if ( in_array( $status, array( 'ready', 'connected', 'active' ), true ) ) {
			return 'READY';
		}
		if ( in_array( $status, array( 'blocked', 'needs_attention' ), true ) ) {
			return 'BLOCKED';
		}
		return 'PENDING';
	}

	/**
	 * All registers (the test one first).
	 *
	 * @return array<int,object>
	 */
	public static function all() {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY environment ASC, created_at ASC, id ASC', Store::t( 'registers' ) ) );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Register by id.
	 *
	 * @param int $id Id.
	 * @return object
	 * @throws KasaException No such register.
	 */
	public static function get( $id ) {
		$row = Store::get( 'registers', (int) $id );
		if ( ! $row ) {
			throw new KasaException( 404, 'NO_REGISTER', 'register not found', 'fix' );
		}
		return $row;
	}

	/**
	 * Active register.
	 *
	 * @return object|null
	 */
	public static function active() {
		$id = (int) Settings::get( 'active_register_id' );
		return $id ? Store::get( 'registers', $id ) : null;
	}

	/**
	 * Trade points.
	 *
	 * @return array<int,object>
	 */
	public static function points() {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY created_at, id', Store::t( 'trade_points' ) ) );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Refresh the copy from Kasa: keys, points with their PRROs as known to the DPS, registers.
	 *
	 * @return void
	 * @throws KasaException Kasa is unavailable.
	 */
	public static function refresh() {
		$client = Connection::admin_client( false );
		$creds  = $client->get( '/v1/credentials' );
		$points = $client->get( '/v1/trade-points' );
		$regs   = $client->get( '/v1/registrars' );
		foreach ( isset( $creds['credentials'] ) && is_array( $creds['credentials'] ) ? $creds['credentials'] : array() as $c ) {
			if ( is_array( $c ) ) {
				Credentials::upsert_from_kasa( $c );
			}
		}
		$live = array();
		foreach ( isset( $regs['registrars'] ) && is_array( $regs['registrars'] ) ? $regs['registrars'] : array() as $r ) {
			if ( is_array( $r ) && isset( $r['fiscalNumber'] ) ) {
				$live[ (string) $r['fiscalNumber'] ] = $r;
			}
		}
		foreach ( isset( $points['tradePoints'] ) && is_array( $points['tradePoints'] ) ? $points['tradePoints'] : array() as $tp ) {
			if ( ! is_array( $tp ) || empty( $tp['id'] ) ) {
				continue;
			}
			self::upsert_point( $tp );
			$app = array();
			foreach ( isset( $tp['registrations'] ) && is_array( $tp['registrations'] ) ? $tp['registrations'] : array() as $reg ) {
				if ( is_array( $reg ) && ! empty( $reg['fiscalNumber'] ) && 'register' === ( isset( $reg['action'] ) ? $reg['action'] : '' ) ) {
					$app[ (string) $reg['fiscalNumber'] ] = true;
				}
			}
			foreach ( isset( $tp['dpsRegistrars'] ) && is_array( $tp['dpsRegistrars'] ) ? $tp['dpsRegistrars'] : array() as $d ) {
				if ( is_array( $d ) && ! empty( $d['fiscalNumber'] ) ) {
					self::upsert_dps_register( $tp, $d, isset( $live[ (string) $d['fiscalNumber'] ] ) ? $live[ (string) $d['fiscalNumber'] ] : null, isset( $app[ (string) $d['fiscalNumber'] ] ) );
				}
			}
		}
		// Connected registers without a point in the cabinet (just registered) and the groups of all registers.
		foreach ( $live as $fn => $r ) {
			$row = Store::by( 'registers', 'fiscal_number', (string) $fn );
			if ( ! $row ) {
				continue;
			}
			$fields = array();
			$status = self::map_registrar_status( isset( $r['status'] ) ? (string) $r['status'] : '' );
			if ( 'local' !== ( isset( $r['environment'] ) ? $r['environment'] : '' ) && ( ! $row->registrar_id || $row->status !== $status ) ) {
				$fields['registrar_id'] = isset( $r['id'] ) ? (string) $r['id'] : $row->registrar_id;
				$fields['connected']    = 1;
				$fields['status']       = 'CLOSING' === $row->status || 'CLOSED' === $row->status ? $row->status : $status;
			}
			$groups = self::tax_groups_from_kasa( isset( $r['taxGroups'] ) ? $r['taxGroups'] : null );
			if ( $groups ) {
				$fields['tax_groups'] = wp_json_encode( $groups );
			}
			if ( $fields ) {
				Store::update( 'registers', (int) $row->id, $fields );
			}
		}
		Connection::update( array( 'registry_synced_at' => Store::now() ) );
	}

	/**
	 * Trade point from Kasa.
	 *
	 * @param array<string,mixed> $tp Trade point.
	 * @return void
	 */
	private static function upsert_point( array $tp ) {
		$fields = array(
			'name'          => isset( $tp['name'] ) ? (string) $tp['name'] : '',
			'tax_object_id' => isset( $tp['taxObjectId'] ) && is_scalar( $tp['taxObjectId'] ) ? (string) $tp['taxObjectId'] : null,
			'address'       => isset( $tp['address'] ) && is_string( $tp['address'] ) ? $tp['address'] : null,
			'status'        => isset( $tp['status'] ) ? substr( (string) $tp['status'], 0, 32 ) : 'draft',
			'receipt_text'  => isset( $tp['receipt'] ) && is_string( $tp['receipt'] ) ? $tp['receipt'] : null,
		);
		$row    = Store::by( 'trade_points', 'kasa_id', (string) $tp['id'] );
		if ( $row ) {
			Store::update( 'trade_points', (int) $row->id, $fields );
		} else {
			Store::insert(
				'trade_points',
				$fields + array(
					'kasa_id' => (string) $tp['id'],
					'source'  => 'form' === ( isset( $tp['source'] ) ? $tp['source'] : '' ) ? 'APP' : 'DPS_SYNC',
				)
			);
		}
	}

	/**
	 * Register from the DPS cabinet (dpsRegistrars of the point) and its live state in Kasa.
	 *
	 * @param array<string,mixed>      $tp   Trade point.
	 * @param array<string,mixed>      $d    PRRO as known to the DPS.
	 * @param array<string,mixed>|null $live Register in Kasa.
	 * @param bool                     $app  Registered through the plugin.
	 * @return void
	 */
	private static function upsert_dps_register( array $tp, array $d, $live, $app ) {
		$status = ! empty( $d['closed'] ) ? 'CLOSED' : ( $live ? self::map_registrar_status( isset( $live['status'] ) ? (string) $live['status'] : '' ) : 'PENDING' );
		$local  = isset( $d['localNumber'] ) ? (string) $d['localNumber'] : '';
		$groups = $live ? self::tax_groups_from_kasa( isset( $live['taxGroups'] ) ? $live['taxGroups'] : null ) : null;
		$fields = array(
			'status'              => $status,
			'connected'           => $live ? 1 : 0,
			'trade_point_kasa_id' => (string) $tp['id'],
			'point_name'          => isset( $tp['name'] ) ? (string) $tp['name'] : null,
			'point_address'       => isset( $tp['address'] ) && is_string( $tp['address'] ) ? $tp['address'] : null,
		);
		if ( $live && ! empty( $live['id'] ) ) {
			$fields['registrar_id'] = (string) $live['id'];
		}
		if ( $groups ) {
			$fields['tax_groups'] = wp_json_encode( $groups );
		}
		if ( ! empty( $d['name'] ) ) {
			$fields['name'] = mb_substr( (string) $d['name'], 0, 255 );
		}
		$row = Store::by( 'registers', 'fiscal_number', (string) $d['fiscalNumber'] );
		if ( $row ) {
			if ( 'CLOSING' === $row->status && 'CLOSED' !== $status ) {
				unset( $fields['status'] );
			}
			if ( $app ) {
				$fields['source'] = 'APP';
			}
			Store::update( 'registers', (int) $row->id, $fields );
			return;
		}
		Store::insert(
			'registers',
			$fields + array(
				'fiscal_number'  => (string) $d['fiscalNumber'],
				'local_number'   => $local,
				'name'           => ! empty( $d['name'] ) ? mb_substr( (string) $d['name'], 0, 255 ) : 'ПРРО ' . $local,
				'environment'    => 'PRODUCTION',
				'source'         => $app ? 'APP' : 'CABINET',
				'credential_ref' => $live && isset( $live['signer']['credentialRef'] ) ? (string) $live['signer']['credentialRef'] : null,
				'tax_groups'     => wp_json_encode( $groups ? $groups : array() ),
			)
		);
	}

	/**
	 * Refresh from the DPS cabinet: company details, the DPS fiscal server, the registry. A cabinet rejection is thrown out.
	 *
	 * @param string|null $ref credentialRef.
	 * @return void
	 * @throws KasaException Cabinet rejection or Kasa error.
	 */
	public static function sync_from_dps( $ref = null ) {
		$error = Verification::sync_cabinet( $ref );
		$body  = array( 'mode' => 'sync' );
		if ( $ref ) {
			$body['credentialRef'] = (string) $ref;
		}
		try {
			Connection::admin_client( false )->post(
				'/v1/dps/objects/sync',
				array(
					'body'            => $body,
					'idempotency_key' => 'objects-sync:' . time(),
					'timeout'         => 60,
				)
			);
		} catch ( KasaException $e ) {
			Events::log( 'dps.objects_sync_failed', array( 'code' => $e->error_code ) );
		}
		self::refresh();
		Events::log( 'dps.synced', array( 'error' => $error ? $error->error_code : null ) );
		if ( $error ) {
			throw $error;
		}
	}

	/**
	 * Cashier name on the receipt: the company for a seal, otherwise the person.
	 *
	 * @param array<string,string|null> $in keyKind, signerName, companyShortName, companyName, ownerName, fallback.
	 * @return string
	 */
	public static function cashier_name_for( array $in ) {
		$t       = static function ( $k ) use ( $in ) {
			$v = isset( $in[ $k ] ) ? trim( (string) $in[ $k ] ) : '';
			return '' !== $v ? $v : null;
		};
		$company = $t( 'companyShortName' ) ? $t( 'companyShortName' ) : $t( 'companyName' );
		$person  = $t( 'signerName' );
		$name    = 'seal' === ( isset( $in['keyKind'] ) ? $in['keyKind'] : '' ) ? ( $company ? $company : $person ) : ( $person ? $person : $company );
		foreach ( array( $name, $t( 'fallback' ), $t( 'ownerName' ), 'Касир' ) as $v ) {
			if ( $v ) {
				return mb_substr( $v, 0, 128 );
			}
		}
		return 'Касир';
	}

	/**
	 * Point address for the receipt header: the point; otherwise the store address with a number and a comma; otherwise the domain.
	 *
	 * @param string|null $point Point address.
	 * @param string|null $shop  Store address.
	 * @param string      $host  Domain.
	 * @return string
	 */
	public static function point_address_for( $point, $shop, $host ) {
		$point = trim( (string) $point );
		if ( '' !== $point ) {
			return mb_substr( $point, 0, 256 );
		}
		$shop = trim( (string) $shop );
		return mb_substr( preg_match( '/\d/', $shop ) && false !== strpos( $shop, ',' ) ? $shop : $host, 0, 256 );
	}

	/**
	 * Tax groups to connect a register with. Groups from Kasa win; a preset saved by an earlier
	 * attempt gives way to the owner's new choice, and an automatic retry ($vat null) keeps it.
	 *
	 * @param array<int,mixed> $stored Groups saved on the register.
	 * @param bool|null        $vat    VAT payer; null — automatic retry.
	 * @return array<int,mixed>
	 */
	public static function groups_for( array $stored, $vat ) {
		$preset = $vat ? self::VAT_GROUPS : self::NON_VAT_GROUPS;
		if ( ! $stored ) {
			return $preset;
		}
		if ( null === $vat ) {
			return $stored;
		}
		// phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- decoded JSON vs constant: same keys and values.
		return self::VAT_GROUPS == $stored || self::NON_VAT_GROUPS == $stored ? $preset : $stored;
	}

	/**
	 * Connect a fiscal register. After that the register key requires a KEP:
	 * without it the register is not activated (flag key_confirm_required).
	 *
	 * @param int       $id  Register.
	 * @param string    $ref credentialRef.
	 * @param bool|null $vat VAT payer; null (automatic retry) keeps the groups saved at the failed attempt.
	 * @return object Register row.
	 * @throws KasaException Kasa refused.
	 */
	public static function connect( $id, $ref, $vat ) {
		$reg    = self::get( $id );
		$conn   = Connection::get();
		$cred   = Credentials::get( $ref );
		$groups = self::groups_for( Store::json( $reg->tax_groups ), $vat );
		$host   = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$shop   = Setup::shop_name();
		$body   = array(
			'environment'   => 'production',
			'fiscalNumber'  => (string) $reg->fiscal_number,
			'localNumber'   => (string) $reg->local_number,
			'credentialRef' => (string) $ref,
			'orgName'       => mb_substr( $conn && $conn->owner_name ? (string) $conn->owner_name : $shop, 0, 256 ),
			'pointName'     => mb_substr( $reg->point_name ? (string) $reg->point_name : $shop, 0, 256 ),
			'pointAddress'  => self::point_address_for( $reg->point_address, Setup::point_address(), $host ),
			'cashierName'   => $reg->cashier_name ? (string) $reg->cashier_name : self::cashier_name_for(
				array(
					'keyKind'          => $cred ? $cred->key_kind : null,
					'signerName'       => $cred ? $cred->full_name : null,
					'companyShortName' => $conn ? $conn->company_short_name : null,
					'companyName'      => $conn ? $conn->company_name : null,
					'ownerName'        => $conn ? $conn->owner_name : null,
				)
			),
			'taxGroups'     => $groups,
			'shiftSettings' => array(
				'autoOpenShift'    => true,
				'autoCloseShiftAt' => '23:45',
			),
		);
		if ( $conn && $conn->owner_tax_id ) {
			$body['tin'] = (string) $conn->owner_tax_id;
		}
		$client = Connection::admin_client( false );
		try {
			$res = $client->post(
				'/v1/registrars',
				array(
					'body'            => $body,
					'idempotency_key' => 'registrar:' . $reg->fiscal_number . ':' . (int) $reg->connect_attempts,
					'timeout'         => 60,
				)
			);
		} catch ( KasaException $e ) {
			$attempts = (int) $reg->connect_attempts + 1;
			$final    = in_array( $e->error_code, self::CONNECT_PERMANENT, true ) || in_array( $e->error_code, array( 'OFFER_ACCEPT_REQUIRED', 'SITE_OWNER_NOT_PINNED' ), true );
			Store::update(
				'registers',
				(int) $reg->id,
				array(
					'credential_ref'   => (string) $ref,
					'tax_groups'       => wp_json_encode( $groups ),
					'connect_attempts' => $attempts,
					'connect_retry_at' => ! $final && $attempts < self::CONNECT_MAX_ATTEMPTS ? Store::now( self::CONNECT_RETRY ) : null,
					'last_error'       => substr( (string) $e->error_code, 0, 64 ),
				)
			);
			throw $e;
		}
		$accepted = ! empty( $res['accepted'] );
		$result   = isset( $res['result'] ) && is_array( $res['result'] ) ? $res['result'] : array();
		$rid      = isset( $result['registrarId'] ) ? (string) $result['registrarId'] : ( isset( $res['registrarId'] ) ? (string) $res['registrarId'] : (string) $reg->registrar_id );
		$kasa     = null;
		try {
			$state = $client->get( '/v1/registrars/' . rawurlencode( (string) $reg->fiscal_number ) . '/state' );
			$kasa  = self::tax_groups_from_kasa( isset( $state['taxGroups'] ) ? $state['taxGroups'] : null );
		} catch ( KasaException $e ) {
			Events::log( 'register.state_failed', array( 'code' => $e->error_code ) );
		}
		$letters = TaxLetters::letters( $kasa ? $kasa : $groups );
		Store::update(
			'registers',
			(int) $reg->id,
			array(
				'registrar_id'         => '' !== $rid ? $rid : null,
				'credential_ref'       => (string) $ref,
				'tax_groups'           => wp_json_encode( $kasa ? $kasa : $groups ),
				'default_tax_letter'   => in_array( (string) $reg->default_tax_letter, $letters, true ) ? (string) $reg->default_tax_letter : (string) $letters[0],
				'cashier_name'         => $body['cashierName'],
				'connected'            => 1,
				'status'               => $accepted ? 'PENDING' : 'READY',
				'last_error'           => null,
				'connect_attempts'     => 0,
				'connect_retry_at'     => null,
				'key_confirm_required' => $reg->register_key_cipher ? 0 : 1,
			)
		);
		Events::log( 'register.connected', array( 'fiscalNumber' => (string) $reg->fiscal_number ) );
		try {
			self::refresh();
		} catch ( KasaException $e ) {
			Events::log( 'registry.refresh_failed', array( 'code' => $e->error_code ) );
		}
		return self::get( $id );
	}

	/**
	 * Why the register cannot be made active; null means it can.
	 *
	 * @param object $reg       Register.
	 * @param bool   $restricted The offer is not accepted (Kasa restriction).
	 * @return string|null NOT_READY | NO_KEY | OFFER_NOT_ACCEPTED.
	 */
	public static function activation_problem( $reg, $restricted ) {
		if ( 'READY' !== $reg->status || ! (int) $reg->connected || ! $reg->registrar_id ) {
			return 'NOT_READY';
		}
		if ( 'PRODUCTION' === $reg->environment && ! $reg->register_key_cipher ) {
			return 'NO_KEY';
		}
		if ( 'PRODUCTION' === $reg->environment && $restricted ) {
			return 'OFFER_NOT_ACCEPTED';
		}
		return null;
	}

	/**
	 * Make the register active.
	 *
	 * @param int $id Register.
	 * @return void
	 * @throws KasaException Not allowed.
	 */
	public static function set_active( $id ) {
		$reg     = self::get( $id );
		$offer   = Offer::get();
		$problem = self::activation_problem( $reg, ! empty( $offer['restricted'] ) );
		if ( null !== $problem ) {
			throw new KasaException( 409, 'NOT_READY' === $problem ? 'REGISTER_NOT_READY' : ( 'NO_KEY' === $problem ? 'REGISTER_KEY_PENDING' : 'OFFER_NOT_ACCEPTED' ), 'register cannot be active', 'fix' );
		}
		Settings::update( array( 'active_register_id' => (int) $reg->id ) );
		Events::log(
			'register.activated',
			array(
				'fiscalNumber' => (string) $reg->fiscal_number,
				'environment'  => (string) $reg->environment,
			)
		);
	}

	/**
	 * If there is no active register, the test one becomes active: the merchant is never left without a register.
	 *
	 * @return void
	 */
	public static function fallback_to_test() {
		if ( self::active() ) {
			return;
		}
		foreach ( self::all() as $r ) {
			if ( 'LOCAL' === $r->environment && 'READY' === $r->status ) {
				Settings::update( array( 'active_register_id' => (int) $r->id ) );
				return;
			}
		}
	}

	/**
	 * Change the signer (POST /v1/registrars/:fn/signer, MFA, without a KEP).
	 *
	 * @param int    $id  Register.
	 * @param string $ref credentialRef.
	 * @return void
	 * @throws KasaException Kasa refused.
	 */
	public static function change_signer( $id, $ref ) {
		$reg = self::get( $id );
		Connection::admin_client()->post(
			'/v1/registrars/' . rawurlencode( (string) $reg->fiscal_number ) . '/signer',
			array(
				'body'            => array( 'credentialRef' => (string) $ref ),
				'idempotency_key' => 'signer-change:' . $reg->fiscal_number . ':' . $ref . ':' . time(),
			)
		);
		Store::update( 'registers', (int) $reg->id, array( 'credential_ref' => (string) $ref ) );
		Events::log(
			'register.signer_changed',
			array(
				'fiscalNumber'  => (string) $reg->fiscal_number,
				'credentialRef' => (string) $ref,
			)
		);
		try {
			self::refresh();
		} catch ( KasaException $e ) {
			Events::log( 'registry.refresh_failed', array( 'code' => $e->error_code ) );
		}
	}

	/**
	 * Close the register in the DPS (1-PRRO, cancellation); Kasa signs it itself with the key (signWith).
	 *
	 * @param int    $id  Register.
	 * @param string $ref credentialRef.
	 * @return void
	 * @throws KasaException Kasa refused or this is the test register.
	 */
	public static function close_register( $id, $ref ) {
		$reg = self::get( $id );
		if ( 'LOCAL' === $reg->environment ) {
			throw new KasaException( 409, 'TEST_REGISTER', 'test register cannot be closed', 'fix' );
		}
		if ( ! $reg->trade_point_kasa_id ) {
			throw new KasaException( 409, 'NO_TRADE_POINT', 'unknown trade point', 'fix' );
		}
		$res = Connection::admin_client()->post(
			'/v1/registrations',
			array(
				'body'            => array(
					'tradePointId' => (string) $reg->trade_point_kasa_id,
					'action'       => 'cancel',
					'fiscalNumber' => (string) $reg->fiscal_number,
					'localNumber'  => (string) $reg->local_number,
					'prroType'     => 'internet',
					'signWith'     => (string) $ref,
				),
				'idempotency_key' => 'registration-cancel:' . $reg->fiscal_number,
				'timeout'         => 60,
			)
		);
		Wizard::submit_form(
			'REGISTRATION',
			(string) $res['id'],
			$ref,
			array(
				'action'        => 'cancel',
				'fiscal_number' => (string) $reg->fiscal_number,
				'name'          => (string) $reg->name,
			)
		);
		Store::update( 'registers', (int) $reg->id, array( 'status' => 'CLOSING' ) );
		if ( (int) Settings::get( 'active_register_id' ) === (int) $reg->id ) {
			Settings::update( array( 'active_register_id' => null ) );
		}
		self::fallback_to_test();
		Events::log( 'register.closing', array( 'fiscalNumber' => (string) $reg->fiscal_number ) );
	}

	/**
	 * Close a trade point (form 20-OPP, sign 6).
	 *
	 * @param string $kasa_id Point in Kasa.
	 * @param string $ref     credentialRef.
	 * @return void
	 * @throws KasaException Kasa refused.
	 */
	public static function close_trade_point( $kasa_id, $ref ) {
		$point = Store::by( 'trade_points', 'kasa_id', (string) $kasa_id );
		$res   = Connection::admin_client()->post(
			'/v1/trade-points/' . rawurlencode( (string) $kasa_id ) . '/close',
			array(
				'body'            => array( 'signWith' => (string) $ref ),
				'idempotency_key' => 'trade-point-close:' . $kasa_id,
				'timeout'         => 60,
			)
		);
		Wizard::submit_form(
			'TRADE_POINT_CLOSE',
			(string) $res['id'],
			$ref,
			array(
				'trade_point_id' => (string) $kasa_id,
				'name'           => $point ? (string) $point->name : null,
			)
		);
	}

	/**
	 * Retry connecting the registers the DPS fiscal server has not opened access to yet (every 60 s).
	 *
	 * @param int $limit At most.
	 * @return int
	 */
	public static function retry_connections( $limit = 10 ) {
		global $wpdb;
		$due = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE connected = 0 AND credential_ref IS NOT NULL AND connect_retry_at IS NOT NULL AND connect_retry_at <= %s LIMIT %d', Store::t( 'registers' ), Store::now(), (int) $limit ) );
		$due = is_array( $due ) ? $due : array();
		foreach ( $due as $reg ) {
			try {
				self::connect( (int) $reg->id, (string) $reg->credential_ref, null );
			} catch ( KasaException $e ) {
				Events::log(
					'register.connect_retry',
					array(
						'fiscalNumber' => (string) $reg->fiscal_number,
						'code'         => $e->error_code,
					)
				);
			}
		}
		return count( $due );
	}

	/**
	 * State of the active register (every 5 min): shift, DPS availability, groups.
	 *
	 * @return void
	 */
	public static function refresh_active_state() {
		$reg = self::active();
		if ( ! $reg || ! $reg->registrar_id ) {
			return;
		}
		try {
			Shifts::read_state( $reg );
			Shifts::refresh_times( $reg );
		} catch ( KasaException $e ) {
			Events::log( 'register.state_failed', array( 'code' => $e->error_code ) );
		}
	}
}
