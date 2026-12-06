<?php
/**
 * Confirmation of a critical action on the Kasa page /connect/confirm.
 *
 * 1. POST /v1/kep/challenges { action, params } with the administrator key (MFA is not needed) →
 *    challengeId, statement, expiresAt (15 minutes).
 * 2. Browser → {KASA}/connect/confirm?challenge=…&redirect_uri=…&state=…&locale=…
 *    redirect_uri has the same origin as the site address of the organization in Kasa. If the owner is
 *    not pinned, a code from an email (disconnect_site, change_site), otherwise a DepositSign signature.
 * 3. Return: kep=signed | kep=confirmed → the action with "kep": { "challengeId" } and MFA;
 *    credential=connected|rotated → the page has already performed the action; error=access_denied
 *    means cancellation.
 *
 * What to run after signing is a name from the closed AFTER list, not a callable from a transient.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Kep;

use MasterKasa\Connect;
use MasterKasa\Connection;
use MasterKasa\Events;
use MasterKasa\Kasa\Client;
use MasterKasa\Kasa\KasaException;
use MasterKasa\Lifecycle;

defined( 'ABSPATH' ) || exit;

/**
 * KEP challenge, redirect to the Kasa page and the action after the return.
 */
final class Confirm {

	/**
	 * Actions after signing: name → Lifecycle method (or "Class::method") with the signature ( array
	 * $params, array|null $kep, array $extra ). A closed list: a foreign name from a transient will not
	 * run. credential is the return from the credential page: the page has already performed the action.
	 */
	const AFTER = array(
		'disconnect'              => 'disconnect',
		'change_site'             => 'change_site',
		'rotate_admin_key_issue'  => 'rotate_admin_key_issue',
		'rotate_admin_key_revoke' => 'rotate_admin_key_revoke',
		'issue_registrar_key'     => 'issue_registrar_key',
		'credential'              => 'MasterKasa\\Keys\\Credentials::after_return',
		'reader_issue'            => 'MasterKasa\\Reader\\Access::issue',
		'reader_rotate_issue'     => 'MasterKasa\\Reader\\Access::rotate_issue',
		'reader_rotate_revoke'    => 'MasterKasa\\Reader\\Access::rotate_revoke',
		'reader_revoke'           => 'MasterKasa\\Reader\\Access::revoke',
	);

	/**
	 * Start a confirmation.
	 *
	 * The same unfinished challenge (action and params match, not expired) is reused: Kasa does not read
	 * Idempotency-Key in POST /v1/kep/challenges, and a double click would create two challenges.
	 *
	 * @param int                 $user_id WordPress user ID.
	 * @param string              $action  Kasa action (disconnect_site, change_site, issue_api_key…).
	 * @param array<string,mixed> $params  Exactly the fields of the action itself.
	 * @param string              $after   Name from AFTER.
	 * @param string|null         $origin  Site address of the organization in Kasa for redirect_uri; null for the stored site_url.
	 * @param array<string,mixed> $extra   Plugin data for the action after signing (not sent to Kasa).
	 * @return array{url?:string,now?:bool,statement?:string} url: where to send the browser; now: KEP is not needed (KEP_OWNER_NOT_PINNED), run at once.
	 * @throws KasaException Kasa refused the request.
	 */
	public static function start( $user_id, $action, array $params, $after, $origin = null, array $extra = array() ) {
		if ( ! isset( self::AFTER[ $after ] ) ) {
			throw new KasaException( 400, 'CONFIRM_UNKNOWN_ACTION', 'unknown after action', 'fix' );
		}
		$row    = Connection::get();
		$origin = null !== $origin ? $origin : ( $row && $row->site_url ? (string) $row->site_url : home_url() );

		$pending = Connect::pending( $user_id );
		if ( $pending && 'confirm' === ( isset( $pending['intent'] ) ? $pending['intent'] : '' ) && empty( $pending['failed'] )
			&& $pending['action'] === $action && wp_json_encode( $pending['params'] ) === wp_json_encode( $params )
			&& (int) $pending['expires_at'] > time() + 60 ) {
			$state            = Connect::new_state();
			$pending['state'] = $state;
			Connect::remember( $user_id, $pending );
			return array(
				'url'       => self::page_url( (string) $pending['challenge_id'], $state, (string) $pending['redirect_uri'] ),
				'statement' => (string) $pending['statement'],
			);
		}

		try {
			$res = Connection::admin_client( false )->post(
				'/v1/kep/challenges',
				array(
					'body' => array(
						'action' => $action,
						'params' => $params ? $params : new \stdClass(),
					),
				)
			);
		} catch ( KasaException $e ) {
			if ( 'KEP_OWNER_NOT_PINNED' === $e->error_code ) {
				// Until the owner is pinned, actions not about the site run without kep (the policy is optional).
				return array( 'now' => true );
			}
			throw $e;
		}
		if ( empty( $res['challengeId'] ) ) {
			throw new KasaException( 502, 'CONNECT_RESPONSE_INVALID', 'no challengeId', 'retry' );
		}
		$state    = Connect::new_state();
		$redirect = Connect::redirect_uri( $origin );
		$expires  = ! empty( $res['expiresAt'] ) ? strtotime( (string) $res['expiresAt'] ) : false;
		Connect::remember(
			$user_id,
			array(
				'state'        => $state,
				'intent'       => 'confirm',
				'challenge_id' => (string) $res['challengeId'],
				'action'       => $action,
				'params'       => $params,
				'after'        => $after,
				'extra'        => $extra,
				'statement'    => isset( $res['statement'] ) ? (string) $res['statement'] : '',
				'expires_at'   => $expires ? $expires : time() + Connect::TTL,
				'redirect_uri' => $redirect,
			)
		);
		Events::log( 'kep.challenge', array( 'action' => $action ) );
		return array(
			'url'       => self::page_url( (string) $res['challengeId'], $state, $redirect ),
			'statement' => isset( $res['statement'] ) ? (string) $res['statement'] : '',
		);
	}

	/**
	 * URL of the confirmation page.
	 *
	 * @param string $challenge_id challengeId.
	 * @param string $state        state.
	 * @param string $redirect     redirect_uri.
	 * @return string
	 */
	public static function page_url( $challenge_id, $state, $redirect ) {
		return Client::base_url() . '/connect/confirm?' . http_build_query(
			array(
				'challenge'    => $challenge_id,
				'redirect_uri' => $redirect,
				'state'        => $state,
				'locale'       => Connect::locale(),
			),
			'',
			'&',
			PHP_QUERY_RFC3986
		);
	}

	/**
	 * Outcome of the return from the page: signed | confirmed | credential | none.
	 *
	 * @param array<string,string> $query Query parameters of the return URL.
	 * @return string
	 */
	public static function outcome( array $query ) {
		if ( ! empty( $query['credential'] ) && in_array( $query['credential'], array( 'connected', 'rotated' ), true ) ) {
			return 'credential';
		}
		$kep = isset( $query['kep'] ) ? (string) $query['kep'] : '';
		return in_array( $kep, array( 'signed', 'confirmed' ), true ) ? $kep : 'none';
	}

	/**
	 * Return from the confirmation page (state is already checked by Connect::take).
	 *
	 * @param array<string,mixed>  $pending Redirect data from the transient.
	 * @param array<string,string> $query   Query parameters of the return URL.
	 * @return array<string,mixed> The message, next (the next Kasa page to open) and tab (tab to return to).
	 * @throws KasaException The action was not performed.
	 */
	public static function finish( array $pending, array $query ) {
		$outcome = self::outcome( $query );
		if ( ! empty( $query['challenge'] ) && (string) $query['challenge'] !== (string) $pending['challenge_id'] ) {
			throw new KasaException( 409, 'KEP_CHALLENGE_MISMATCH', 'challenge in the callback differs', 'fix' );
		}
		if ( 'credential' === $outcome ) {
			Events::log( 'kep.credential', array( 'action' => (string) $pending['action'] ) );
			if ( 'credential' === ( isset( $pending['after'] ) ? $pending['after'] : '' ) ) {
				return \MasterKasa\Keys\Credentials::after_return( $pending, (string) \MasterKasa\Keys\Credentials::return_kind( $query ) );
			}
			return array( 'message' => __( 'Kasa saved the signing key details.', 'masterkasa' ) );
		}
		if ( 'credential' === ( isset( $pending['after'] ) ? $pending['after'] : '' ) ) {
			// The credential page returns credential=…; without it the key is not connected.
			throw new KasaException( 409, 'KEP_CHALLENGE_NOT_SIGNED', 'no credential in the callback', 'fix' );
		}
		if ( 'none' === $outcome ) {
			throw new KasaException( 409, 'KEP_CHALLENGE_NOT_SIGNED', 'no kep in the callback', 'fix' );
		}
		Events::log(
			'kep.confirmed',
			array(
				'action' => (string) $pending['action'],
				'method' => $outcome,
			)
		);
		return self::run( (string) $pending['after'], (array) $pending['params'], array( 'challengeId' => (string) $pending['challenge_id'] ), isset( $pending['extra'] ) ? (array) $pending['extra'] : array() );
	}

	/**
	 * Run an action from the AFTER list.
	 *
	 * @param string                    $after  Name.
	 * @param array<string,mixed>       $params Challenge parameters.
	 * @param array<string,string>|null $kep    { challengeId }, or null for no confirmation.
	 * @param array<string,mixed>       $extra  Plugin data.
	 * @return array<string,mixed> message, next, tab.
	 * @throws KasaException Unknown action, or Kasa refused the request.
	 */
	public static function run( $after, array $params, $kep, array $extra = array() ) {
		if ( ! isset( self::AFTER[ $after ] ) ) {
			throw new KasaException( 400, 'CONFIRM_UNKNOWN_ACTION', 'unknown after action', 'fix' );
		}
		$method   = self::AFTER[ $after ];
		$callable = false !== strpos( $method, '::' ) ? $method : array( Lifecycle::class, $method );
		return call_user_func( $callable, $params, $kep, $extra );
	}
}
