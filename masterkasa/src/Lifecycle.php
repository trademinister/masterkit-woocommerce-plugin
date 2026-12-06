<?php
/**
 * Connection lifecycle actions: disconnection, site address change, site copy, administrator key
 * rotation, register key after confirmation.
 *
 * Actions that need confirmation on a Kasa page are called from Kep\Confirm::run() with $kep = {
 * challengeId } (or null if no confirmation is needed).
 *
 * @package MasterKasa
 */

namespace MasterKasa;

use MasterKasa\Kasa\Client;
use MasterKasa\Kasa\KasaException;
use MasterKasa\Kep\Confirm;

defined( 'ABSPATH' ) || exit;

/**
 * Disconnection, address, rotation.
 */
final class Lifecycle {

	/** Label of the plugin keys in Kasa. */
	const KEY_LABEL = 'woocommerce';

	/** Reason for revoking the old administrator key (3–200 characters). */
	const ROTATE_REASON = 'rotated by the WooCommerce plugin';

	/**
	 * Start the disconnection: a disconnect_site {} challenge and the Kasa page.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return array{url?:string,now?:bool,statement?:string}
	 * @throws KasaException Kasa refused the request.
	 */
	public static function start_disconnect( $user_id ) {
		return Confirm::start( $user_id, 'disconnect_site', array(), 'disconnect' );
	}

	/**
	 * Disconnection after confirmation: POST /v1/connect/disconnect { kep } with MFA.
	 *
	 * The webhook is deleted before the call: Kasa revokes the key of this very request, so after a 200
	 * response there is nothing left to delete the webhook with, and Kasa itself does not turn the
	 * endpoint off on disconnection. If the disconnection fails, the setup task registers the webhook
	 * again.
	 *
	 * @param array<string,mixed>       $params Challenge parameters ({}).
	 * @param array<string,string>|null $kep    { challengeId }.
	 * @param array<string,mixed>       $extra  Not used.
	 * @return array{message:string}
	 * @throws KasaException Kasa refused the request.
	 */
	public static function disconnect( array $params, $kep, array $extra = array() ) {
		unset( $params, $extra );
		$client = Connection::admin_client();
		Webhook::unregister( $client );
		$body = $kep ? array( 'kep' => $kep ) : new \stdClass();
		try {
			$res = $client->post( '/v1/connect/disconnect', array( 'body' => $body ) );
		} catch ( KasaException $e ) {
			Jobs::schedule_setup( 0 );
			throw $e;
		}
		Connection::wipe_local( 'disconnected' );
		Events::log(
			'connect.disconnected',
			array(
				'revokedKeys'   => isset( $res['revokedKeys'] ) ? (int) $res['revokedKeys'] : null,
				'closingShifts' => isset( $res['closingShifts'] ) && is_array( $res['closingShifts'] ) ? count( $res['closingShifts'] ) : 0,
			)
		);
		return array( 'message' => __( 'The site is disconnected from Kasa. Its access keys are revoked; receipts and their history stay on this site.', 'masterkasa' ) );
	}

	/**
	 * "This is a copy of the site": only erases the keys locally. POST /v1/connect/disconnect is never
	 * called from a copy: it would disconnect the live site.
	 *
	 * @return array{message:string}
	 */
	public static function forget_copy() {
		Connection::wipe_local( 'copy' );
		return array( 'message' => __( 'Kasa keys are removed from this copy of the site. The original site keeps working. Connect this copy to Kasa separately if needed.', 'masterkasa' ) );
	}

	/**
	 * "This is the same site": a change_site { siteUrl } challenge and the Kasa page. redirect_uri is
	 * built from the old address: Kasa accepts the return only on the origin of the organization address.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return array{url?:string,now?:bool,statement?:string}
	 * @throws KasaException Kasa refused the request or does not accept the site address.
	 */
	public static function start_change_site( $user_id ) {
		$new = Connection::current_site_url();
		if ( null === $new ) {
			throw new KasaException( 422, 'SITE_URL_INVALID', 'home_url is not https', 'fix' );
		}
		$row = Connection::get();
		return Confirm::start( $user_id, 'change_site', array( 'siteUrl' => $new ), 'change_site', $row ? (string) $row->site_url : null );
	}

	/**
	 * Address change after confirmation: PATCH /v1/connect/site { siteUrl, kep } with MFA. The
	 * confirmation returns the browser to the old address: if it no longer opens, the reliable way is to
	 * connect the same organization again.
	 *
	 * @param array<string,mixed>       $params { siteUrl }.
	 * @param array<string,string>|null $kep    { challengeId }.
	 * @param array<string,mixed>       $extra  Not used.
	 * @return array{message:string}
	 * @throws KasaException Kasa refused the request.
	 */
	public static function change_site( array $params, $kep, array $extra = array() ) {
		unset( $extra );
		$body = array( 'siteUrl' => (string) $params['siteUrl'] );
		if ( $kep ) {
			$body['kep'] = $kep;
		}
		$res  = Connection::admin_client()->patch( '/v1/connect/site', array( 'body' => $body ) );
		$site = isset( $res['siteUrl'] ) ? Connection::normalize_site_url( (string) $res['siteUrl'] ) : null;
		Connection::update(
			array(
				'site_url'     => null !== $site ? $site : (string) $params['siteUrl'],
				'setup_status' => 'CONNECTED',
				'setup_error'  => null,
			)
		);
		Events::log( 'connect.site_changed', array( 'changed' => ! empty( $res['changed'] ) ) );
		Jobs::schedule_setup( 0 );
		return array( 'message' => __( 'Kasa now knows the new address of this site. Receipts continue.', 'masterkasa' ) );
	}

	/**
	 * Principal of the administrator key: from the database or GET /v1/principals by the keyId of the key.
	 *
	 * @return string
	 * @throws KasaException Principal not found.
	 */
	public static function admin_principal_id() {
		$row = Connection::get();
		if ( $row && ! empty( $row->admin_principal_id ) ) {
			return (string) $row->admin_principal_id;
		}
		$key_id = Client::key_id( (string) Connection::admin_key() );
		$list   = Connection::admin_client( false )->get( '/v1/principals' );
		foreach ( isset( $list['principals'] ) && is_array( $list['principals'] ) ? $list['principals'] : array() as $p ) {
			foreach ( isset( $p['keys'] ) && is_array( $p['keys'] ) ? $p['keys'] : array() as $k ) {
				if ( is_array( $k ) && isset( $k['keyId'] ) && $k['keyId'] === $key_id ) {
					Connection::update( array( 'admin_principal_id' => (string) $p['principalId'] ) );
					return (string) $p['principalId'];
				}
			}
		}
		throw new KasaException( 404, 'PRINCIPAL_NOT_FOUND', 'admin principal not found', 'fix' );
	}

	/**
	 * "Update the access key": issue a new key (issue_api_key), then revoke the old one (revoke_api_key).
	 * Once the owner is pinned, each step is confirmed on a Kasa page; before that no confirmation is
	 * needed.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return array{url?:string,message?:string}
	 * @throws KasaException Kasa refused the request.
	 */
	public static function start_rotation( $user_id ) {
		$principal = self::admin_principal_id();
		$params    = array(
			'principalId' => $principal,
			'label'       => self::KEY_LABEL,
		);
		$extra     = array( 'oldKeyId' => Client::key_id( (string) Connection::admin_key() ) );
		$start     = Confirm::start( $user_id, 'issue_api_key', $params, 'rotate_admin_key_issue', null, $extra );
		if ( ! empty( $start['now'] ) ) {
			return self::rotate_admin_key_issue( $params, null, $extra );
		}
		return $start;
	}

	/**
	 * Issue a new key and switch to it; then revoke the old one.
	 *
	 * @param array<string,mixed>       $params { principalId, label }.
	 * @param array<string,string>|null $kep    { challengeId } or null.
	 * @param array<string,mixed>       $extra  { oldKeyId }.
	 * @return array{message:string,url?:string}
	 * @throws KasaException Kasa refused the request.
	 */
	public static function rotate_admin_key_issue( array $params, $kep, array $extra = array() ) {
		$body = array( 'label' => (string) $params['label'] );
		if ( $kep ) {
			$body['kep'] = $kep;
		}
		$res = Connection::admin_client()->post( '/v1/principals/' . rawurlencode( (string) $params['principalId'] ) . '/keys', array( 'body' => $body ) );
		if ( empty( $res['apiKey'] ) ) {
			throw new KasaException( 502, 'CONNECT_RESPONSE_INVALID', 'no apiKey', 'retry' );
		}
		$expires = ! empty( $res['expiresAt'] ) ? strtotime( (string) $res['expiresAt'] ) : false;
		Connection::update(
			array(
				'admin_api_key_cipher' => Crypto::encrypt( (string) $res['apiKey'] ),
				'admin_key_expires_at' => gmdate( 'Y-m-d H:i:s', $expires ? $expires : time() + Connection::KEY_TTL_DAYS * DAY_IN_SECONDS ),
				'admin_principal_id'   => (string) $params['principalId'],
				'mfa_token_cipher'     => null,
				'mfa_token_expires_at' => null,
			)
		);
		Events::log( 'connect.admin_key_issued', array( 'keyId' => isset( $res['keyId'] ) ? (string) $res['keyId'] : null ) );

		$old = isset( $extra['oldKeyId'] ) ? (string) $extra['oldKeyId'] : '';
		if ( '' === $old ) {
			return array( 'message' => __( 'The access key is updated.', 'masterkasa' ) );
		}
		$revoke = array(
			'principalId' => (string) $params['principalId'],
			'keyId'       => $old,
			'reason'      => self::ROTATE_REASON,
		);
		$start  = Confirm::start( get_current_user_id(), 'revoke_api_key', $revoke, 'rotate_admin_key_revoke' );
		if ( ! empty( $start['now'] ) ) {
			return self::rotate_admin_key_revoke( $revoke, null );
		}
		return array(
			'message' => __( 'The new access key works. Confirm revoking the old key on the Kasa page.', 'masterkasa' ),
			'next'    => (string) $start['url'],
		);
	}

	/**
	 * Revoke the old key: DELETE /v1/principals/:id/keys/:keyId { reason, kep } with the new key.
	 *
	 * @param array<string,mixed>       $params { principalId, keyId, reason }.
	 * @param array<string,string>|null $kep    { challengeId } or null.
	 * @param array<string,mixed>       $extra  Not used.
	 * @return array{message:string}
	 * @throws KasaException Kasa refused the request.
	 */
	public static function rotate_admin_key_revoke( array $params, $kep, array $extra = array() ) {
		unset( $extra );
		$body = array( 'reason' => (string) $params['reason'] );
		if ( $kep ) {
			$body['kep'] = $kep;
		}
		try {
			Connection::admin_client()->delete( '/v1/principals/' . rawurlencode( (string) $params['principalId'] ) . '/keys/' . rawurlencode( (string) $params['keyId'] ), array( 'body' => $body ) );
		} catch ( KasaException $e ) {
			if ( 404 !== $e->status ) {
				throw $e;
			}
		}
		Events::log( 'connect.admin_key_revoked', array( 'keyId' => (string) $params['keyId'] ) );
		return array( 'message' => __( 'The access key is updated and the old key is revoked.', 'masterkasa' ) );
	}

	/**
	 * Register key after confirmation on the Kasa page.
	 *
	 * @param array<string,mixed>       $params { fiscalNumber, label, cashierName? }.
	 * @param array<string,string>|null $kep    { challengeId } or null.
	 * @param array<string,mixed>       $extra  Not used.
	 * @return array{message:string}
	 * @throws KasaException Kasa refused the request.
	 */
	public static function issue_registrar_key( array $params, $kep, array $extra = array() ) {
		unset( $extra );
		Setup::issue_register_key( (string) $params['fiscalNumber'], $kep );
		return array( 'message' => __( 'The register key is issued.', 'masterkasa' ) );
	}

	/**
	 * Start the confirmation of a register key.
	 *
	 * @param int    $user_id       WordPress user ID.
	 * @param string $fiscal_number Fiscal number.
	 * @return array{url?:string,message?:string}
	 * @throws KasaException Kasa refused the request.
	 */
	public static function start_register_key( $user_id, $fiscal_number ) {
		$params = Setup::register_key_params( $fiscal_number );
		$start  = Confirm::start( $user_id, 'issue_registrar_key', $params, 'issue_registrar_key' );
		if ( ! empty( $start['now'] ) ) {
			return self::issue_registrar_key( $params, null );
		}
		return $start;
	}
}
