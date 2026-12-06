<?php
/**
 * Redirects to Kasa pages and returns from them.
 *
 * Connecting is OAuth 2.0 authorization code + PKCE (RFC 7636): button → browser to the Kasa page
 * /connect (email, code from the message, offer) → return to
 * admin-post.php?action=masterkasa_connect with code and state → exchange of the code for the
 * administrator key, POST /v1/connect/token. No external requests are made before the button is
 * pressed; the redirect URL contains no personal data.
 *
 * Returns from all Kasa pages (/connect, /connect?intent=offer, /connect/confirm) come to one address.
 * Which return it is, is decided by the intent in the user's transient, not by the URL parameters:
 * state is checked before any action and is discarded at once.
 *
 * @package MasterKasa
 */

namespace MasterKasa;

use MasterKasa\Install\Options;
use MasterKasa\Kasa\Client;
use MasterKasa\Kasa\KasaException;

defined( 'ABSPATH' ) || exit;

/**
 * Redirect to a Kasa page and handling of the return.
 */
final class Connect {

	/** The admin-post action for the return from a Kasa page. */
	const CALLBACK_ACTION = 'masterkasa_connect';

	/** Lifetime of state and code_verifier in seconds (a KEP challenge lives as long: 15 minutes). */
	const TTL = 900;

	/** Pause in seconds before exchanging the code again after a dropped connection (the Kasa window is 60 s). */
	const REEXCHANGE_DELAY = 2;

	/**
	 * Return URL: admin-post.php of this site. For /connect/confirm Kasa requires the origin of the
	 * organization address, so the origin is replaced with that of the stored site_url (address change).
	 *
	 * @param string|null $origin_of Address to take the origin from; null for the current site.
	 * @return string
	 */
	public static function redirect_uri( $origin_of = null ) {
		$url = admin_url( 'admin-post.php?action=' . self::CALLBACK_ACTION );
		if ( null === $origin_of ) {
			return $url;
		}
		$to   = wp_parse_url( $origin_of );
		$from = wp_parse_url( $url );
		if ( ! is_array( $to ) || ! is_array( $from ) || empty( $to['host'] ) || empty( $from['host'] ) ) {
			return $url;
		}
		$from_origin = $from['scheme'] . '://' . $from['host'] . ( isset( $from['port'] ) ? ':' . $from['port'] : '' );
		$to_origin   = $to['scheme'] . '://' . $to['host'] . ( isset( $to['port'] ) ? ':' . $to['port'] : '' );
		return $to_origin . substr( $url, strlen( $from_origin ) );
	}

	/**
	 * BASE64URL without padding.
	 *
	 * @param string $bytes Bytes.
	 * @return string
	 */
	public static function base64url( $bytes ) {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- base64url for PKCE (RFC 7636), not obfuscation.
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' );
	}

	/**
	 * PKCE: code_challenge = BASE64URL(SHA-256(code_verifier)).
	 *
	 * @param string $verifier code_verifier.
	 * @return string
	 */
	public static function challenge( $verifier ) {
		return self::base64url( hash( 'sha256', $verifier, true ) );
	}

	/**
	 * New state (64 hex characters, the format Kasa accepts).
	 *
	 * @return string
	 */
	public static function new_state() {
		return bin2hex( random_bytes( 32 ) );
	}

	/**
	 * Language of the Kasa pages.
	 *
	 * @return string uk | en
	 */
	public static function locale() {
		return 0 === strpos( determine_locale(), 'uk' ) ? 'uk' : 'en';
	}

	/**
	 * Remember the user's redirect (one per user: a new one replaces the previous one).
	 *
	 * @param int                 $user_id WordPress user ID.
	 * @param array<string,mixed> $data    The state, the intent and the intent data.
	 * @return void
	 */
	public static function remember( $user_id, array $data ) {
		$data['created_at'] = time();
		set_transient( Options::CONNECT_TRANSIENT_PREFIX . (int) $user_id, $data, self::TTL );
	}

	/**
	 * The user's unfinished redirect.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return array<string,mixed>|null
	 */
	public static function pending( $user_id ) {
		$p = get_transient( Options::CONNECT_TRANSIENT_PREFIX . (int) $user_id );
		return is_array( $p ) && ! empty( $p['state'] ) ? $p : null;
	}

	/**
	 * Forget the redirect.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return void
	 */
	public static function forget( $user_id ) {
		delete_transient( Options::CONNECT_TRANSIENT_PREFIX . (int) $user_id );
	}

	/**
	 * URL of the Kasa connection page (intent=connect) or of the page for accepting a new offer version
	 * (intent=offer: the same parameters, PKCE is required, but there will be no exchange code).
	 *
	 * @param int    $user_id WordPress user ID.
	 * @param string $intent  connect | offer.
	 * @return string
	 */
	public static function start_url( $user_id, $intent = 'connect' ) {
		$intent   = 'offer' === $intent ? 'offer' : 'connect';
		$state    = self::new_state();
		$verifier = self::base64url( random_bytes( 32 ) );
		self::remember(
			$user_id,
			array(
				'state'    => $state,
				'intent'   => $intent,
				'verifier' => $verifier,
			)
		);
		$params = array(
			'client'                => 'woocommerce',
			'site_url'              => self::site_url_param(),
			'site_name'             => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'redirect_uri'          => self::redirect_uri(),
			'state'                 => $state,
			'code_challenge'        => self::challenge( $verifier ),
			'code_challenge_method' => 'S256',
			'locale'                => self::locale(),
			'plugin_version'        => MASTERKASA_VERSION,
		);
		if ( 'offer' === $intent ) {
			$params['intent'] = 'offer';
		}
		return Client::base_url() . '/connect?' . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * The site_url parameter for /connect: normalized home_url(), as Kasa will store it.
	 *
	 * @return string
	 */
	private static function site_url_param() {
		$n = Connection::current_site_url();
		return null !== $n ? $n : untrailingslashit( home_url() );
	}

	/**
	 * Handle the return: check and discard state, return the intent and its data.
	 *
	 * @param int                  $user_id WordPress user ID.
	 * @param array<string,string> $query   Query parameters of the return URL.
	 * @return array<string,mixed> Redirect data from the transient.
	 * @throws KasaException Invalid state or cancellation on the Kasa page.
	 */
	public static function take( $user_id, array $query ) {
		$pending = self::pending( $user_id );
		$state   = isset( $query['state'] ) ? (string) $query['state'] : '';
		if ( ! $pending || '' === $state || ! hash_equals( (string) $pending['state'], $state ) ) {
			throw new KasaException( 400, 'CONNECT_STATE_INVALID', 'state mismatch', 'fix' );
		}
		self::forget( $user_id );
		if ( ! empty( $query['error'] ) ) {
			throw new KasaException( 400, 'CONNECT_CANCELLED', 'cancelled on the Kasa page', 'fix' );
		}
		return $pending;
	}

	/**
	 * Return with intent=offer: Kasa answers ?offer=accepted (also when the version was already accepted).
	 *
	 * @param array<string,string> $query Query parameters of the return URL.
	 * @return bool
	 */
	public static function offer_accepted( array $query ) {
		return isset( $query['offer'] ) && 'accepted' === $query['offer'];
	}

	/**
	 * Exchange the code for the administrator key. If the network connection drops, the exchange is
	 * repeated once: Kasa accepts the same code and codeVerifier for 60 s if the issued key has not been
	 * used yet.
	 *
	 * @param array<string,mixed>  $pending Redirect data from the transient (verifier).
	 * @param array<string,string> $query   code.
	 * @return array{created:bool}
	 * @throws KasaException Kasa refused the request.
	 */
	public static function exchange( array $pending, array $query ) {
		if ( empty( $query['code'] ) ) {
			throw new KasaException( 400, 'CONNECT_CODE_MISSING', 'no code in the callback', 'fix' );
		}
		$request = array(
			'body' => array(
				'code'         => (string) $query['code'],
				'codeVerifier' => (string) $pending['verifier'],
				'redirectUri'  => self::redirect_uri(),
			),
		);
		try {
			$res = ( new Client( null, null, 'none' ) )->post( '/v1/connect/token', $request );
		} catch ( KasaException $e ) {
			if ( 'network' !== $e->classify() ) {
				throw $e;
			}
			sleep( self::REEXCHANGE_DELAY );
			$res = ( new Client( null, null, 'none' ) )->post( '/v1/connect/token', $request );
		}
		if ( empty( $res['apiKey'] ) || empty( $res['tenantId'] ) ) {
			throw new KasaException( 502, 'CONNECT_RESPONSE_INVALID', 'incomplete token response', 'retry' );
		}

		$now      = gmdate( 'Y-m-d H:i:s' );
		$site     = isset( $res['siteUrl'] ) ? Connection::normalize_site_url( (string) $res['siteUrl'] ) : null;
		$previous = Connection::get();
		Connection::replace(
			array(
				'tenant_id'            => (string) $res['tenantId'],
				'admin_api_key_cipher' => Crypto::encrypt( (string) $res['apiKey'] ),
				// The response has no expiry date: the key is issued for 365 days.
				'admin_key_expires_at' => gmdate( 'Y-m-d H:i:s', time() + Connection::KEY_TTL_DAYS * DAY_IN_SECONDS ),
				'site_url'             => null !== $site ? $site : self::site_url_param(),
				'owner_email'          => isset( $res['ownerEmail'] ) ? (string) $res['ownerEmail'] : null,
				'owner_confirmed'      => ! empty( $res['owner']['confirmed'] ) ? 1 : 0,
				'api_access'           => 'public',
				'setup_status'         => 'CONNECTED',
				'connected_at'         => $now,
			)
		);
		$created = ! empty( $res['created'] );
		Events::log(
			$created ? 'connect.connected' : 'connect.reconnected',
			array(
				'keyId'         => Client::key_id( (string) $res['apiKey'] ),
				'sameOrg'       => $previous && (string) $previous->tenant_id === (string) $res['tenantId'],
				'ownerPinned'   => ! empty( $res['owner']['confirmed'] ),
				'previousState' => $previous ? (string) $previous->setup_status : 'NONE',
			)
		);
		return array( 'created' => $created );
	}
}
