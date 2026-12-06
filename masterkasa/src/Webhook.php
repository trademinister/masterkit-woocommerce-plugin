<?php
/**
 * Kasa webhook: REST masterkasa/v1/kasa/<hook_token>.
 *
 * Kasa signs the body: x-masterkit-signature: t=<unix>,v1=<hex HMAC-SHA256(secret, "<t>.<rawBody>")>.
 * The window is 300 s. Delivery order is not guaranteed and repeats happen, so events are deduplicated
 * by eventId (7 days). The response is fast, the work is done by an Action Scheduler task. The webhook
 * only wakes the plugin up: polling remains the main path, and on sites without public https the
 * plugin works without the webhook.
 *
 * @package MasterKasa
 */

namespace MasterKasa;

use MasterKasa\Install\Options;
use MasterKasa\Kasa\Client;
use MasterKasa\Kasa\KasaException;

defined( 'ABSPATH' ) || exit;

/**
 * Registration, receiving and handling of events.
 */
final class Webhook {

	/** REST namespace. */
	const REST_NS = 'masterkasa/v1';

	/** Signature window in seconds. */
	const WINDOW = 300;

	/** How long accepted eventIds are remembered. */
	const SEEN_TTL = 7 * DAY_IN_SECONDS;

	/** Core events. The Billing module adds the billing ones (the masterkasa_webhook_events filter). */
	const EVENTS = array( 'document.registered', 'receipt.issued_offline', 'billing.offer_accept_required', 'billing.offer_accepted' );

	/**
	 * REST route.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_route' ) );
	}

	/**
	 * Route masterkasa/v1/kasa/<hook_token>.
	 *
	 * @return void
	 */
	public static function register_route() {
		register_rest_route(
			self::REST_NS,
			'/kasa/(?P<token>[0-9a-f]{64})',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'receive' ),
				// Called by Kasa, not by a WordPress user: protected by the HMAC signature of the body and an opaque token in the URL.
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Webhook URL of this site (rest_url: with plain permalinks it is ?rest_route=).
	 *
	 * @param object|null $row Connection row.
	 * @return string
	 */
	public static function url( $row = null ) {
		$row = $row ? $row : Connection::get();
		return rest_url( self::REST_NS . '/kasa/' . ( $row ? (string) $row->hook_token : '' ) );
	}

	/**
	 * Why the webhook cannot be registered (https and a public host); null if it can.
	 *
	 * @param string|null $url URL; the webhook URL by default.
	 * @return string|null not_https | private_host
	 */
	public static function public_url_problem( $url = null ) {
		$url = null === $url ? self::url() : $url;
		$p   = wp_parse_url( $url );
		if ( ! is_array( $p ) || 'https' !== ( isset( $p['scheme'] ) ? strtolower( $p['scheme'] ) : '' ) || isset( $p['user'] ) ) {
			return 'not_https';
		}
		$host = isset( $p['host'] ) ? strtolower( trim( $p['host'], '[]' ) ) : '';
		if ( '' === $host || Connection::is_loopback_host( $host ) ) {
			return 'private_host';
		}
		$ips = filter_var( $host, FILTER_VALIDATE_IP ) ? array( $host ) : (array) gethostbynamel( $host );
		if ( ! $ips ) {
			return 'private_host';
		}
		foreach ( $ips as $ip ) {
			if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) || self::is_shared_address( $ip ) ) {
				return 'private_host';
			}
		}
		return null;
	}

	/**
	 * Carrier-grade NAT, 100.64.0.0/10 (RFC 6598): not reachable from the internet.
	 *
	 * @param string $ip IP address.
	 * @return bool
	 */
	public static function is_shared_address( $ip ) {
		$parts = explode( '.', (string) $ip );
		return 4 === count( $parts ) && '100' === $parts[0] && (int) $parts[1] >= 64 && (int) $parts[1] <= 127;
	}

	/**
	 * The WEBHOOK_REGISTERED setup step: register the webhook if the site is public https. Kasa does not
	 * read Idempotency-Key in POST /v1/webhooks: first GET /v1/webhooks and deletion of the site's own
	 * previous webhook by URL (its secret may be unknown on this site). A registration error does not stop
	 * the setup: receipts work by polling.
	 *
	 * @return void
	 * @throws KasaException Access lost (other errors only go to the log).
	 */
	public static function ensure() {
		$row = Connection::get();
		if ( ! $row ) {
			return;
		}
		if ( $row->kasa_webhook_id && null !== Crypto::decrypt( $row->kasa_webhook_secret_cipher ) ) {
			return;
		}
		$url = self::url( $row );
		if ( null !== self::public_url_problem( $url ) ) {
			return;
		}
		try {
			$client = Connection::admin_client( false );
			self::delete_matching( $client, $url );
			/**
			 * Events the Kasa webhook subscribes to. The Billing module adds billing.*.
			 *
			 * @since 0.3.0
			 * @param string[] $events Event names.
			 */
			$events = (array) apply_filters( 'masterkasa_webhook_events', self::EVENTS );
			$res    = $client->post(
				'/v1/webhooks',
				array(
					'body' => array(
						'url'    => $url,
						'events' => array_values( array_unique( array_map( 'strval', $events ) ) ),
					),
				)
			);
			if ( empty( $res['id'] ) || empty( $res['secret'] ) ) {
				throw new KasaException( 502, 'CONNECT_RESPONSE_INVALID', 'no webhook id/secret', 'retry' );
			}
			Connection::update(
				array(
					'kasa_webhook_id'            => (string) $res['id'],
					'kasa_webhook_secret_cipher' => Crypto::encrypt( (string) $res['secret'] ),
				)
			);
			Events::log( 'webhook.registered', array() );
		} catch ( KasaException $e ) {
			if ( 'access_lost' === $e->classify() ) {
				throw $e;
			}
			Events::log(
				'webhook.register_failed',
				array(
					'code'          => $e->error_code,
					'correlationId' => $e->correlation_id,
				)
			);
		}
	}

	/**
	 * Delete the organization's webhooks with the URL of this site.
	 *
	 * @param Client $client Client with the administrator key.
	 * @param string $url    URL.
	 * @return void
	 * @throws KasaException Kasa refused the request.
	 */
	private static function delete_matching( Client $client, $url ) {
		$list = $client->get( '/v1/webhooks' );
		foreach ( isset( $list['webhooks'] ) && is_array( $list['webhooks'] ) ? $list['webhooks'] : array() as $w ) {
			if ( is_array( $w ) && isset( $w['url'], $w['id'] ) && $w['url'] === $url && ! empty( $w['active'] ) ) {
				$client->delete( '/v1/webhooks/' . rawurlencode( (string) $w['id'] ) );
			}
		}
	}

	/**
	 * Delete the site's own webhook before disconnecting (errors do not prevent the disconnection).
	 *
	 * @param Client $client Client with the administrator key.
	 * @return void
	 */
	public static function unregister( Client $client ) {
		$row = Connection::get();
		if ( ! $row || ! $row->kasa_webhook_id ) {
			return;
		}
		try {
			$client->delete( '/v1/webhooks/' . rawurlencode( (string) $row->kasa_webhook_id ) );
		} catch ( KasaException $e ) {
			Events::log( 'webhook.unregister_failed', array( 'code' => $e->error_code ) );
		}
		Connection::update(
			array(
				'kasa_webhook_id'            => null,
				'kasa_webhook_secret_cipher' => null,
			)
		);
	}

	/**
	 * Signature check.
	 *
	 * @param string $header The x-masterkit-signature header.
	 * @param string $raw    Raw body.
	 * @param string $secret Webhook secret.
	 * @param int    $now    Current time.
	 * @return bool
	 */
	public static function verify( $header, $raw, $secret, $now ) {
		$t = null;
		$v = array();
		foreach ( explode( ',', (string) $header ) as $part ) {
			$kv = explode( '=', trim( $part ), 2 );
			if ( 2 !== count( $kv ) ) {
				continue;
			}
			if ( 't' === $kv[0] && ctype_digit( $kv[1] ) ) {
				$t = (int) $kv[1];
			} elseif ( 'v1' === $kv[0] ) {
				$v[] = $kv[1];
			}
		}
		if ( null === $t || ! $v || abs( (int) $now - $t ) > self::WINDOW || '' === (string) $secret ) {
			return false;
		}
		$expected = hash_hmac( 'sha256', $t . '.' . $raw, (string) $secret );
		foreach ( $v as $sig ) {
			if ( hash_equals( $expected, strtolower( $sig ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Receiving: signature, deduplication, a fast 200 and a task.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function receive( $request ) {
		$row    = Connection::get();
		$secret = $row ? Crypto::decrypt( $row->kasa_webhook_secret_cipher ) : null;
		$token  = (string) $request->get_param( 'token' );
		if ( ! $row || null === $secret || ! hash_equals( (string) $row->hook_token, $token ) ) {
			return new \WP_REST_Response( array( 'ok' => false ), 401 );
		}
		$raw = (string) $request->get_body();
		if ( ! self::verify( (string) $request->get_header( 'x-masterkit-signature' ), $raw, $secret, time() ) ) {
			return new \WP_REST_Response( array( 'ok' => false ), 401 );
		}
		$event = json_decode( $raw, true );
		if ( ! is_array( $event ) || empty( $event['eventId'] ) || empty( $event['eventType'] ) ) {
			return new \WP_REST_Response( array( 'ok' => false ), 400 );
		}
		$seen = Options::WEBHOOK_SEEN_PREFIX . sha1( (string) $event['eventId'] );
		if ( false !== get_transient( $seen ) ) {
			return new \WP_REST_Response( array( 'ok' => true ), 200 );
		}
		set_transient( $seen, 1, self::SEEN_TTL );
		$args = array(
			'type'        => (string) $event['eventType'],
			'receiptId'   => isset( $event['receiptId'] ) && is_string( $event['receiptId'] ) ? $event['receiptId'] : null,
			'operationId' => isset( $event['operationId'] ) && is_string( $event['operationId'] ) ? $event['operationId'] : null,
		);
		if ( Jobs::available() ) {
			as_enqueue_async_action( Jobs::WEBHOOK, array( $args ), Options::AS_GROUP );
		}
		return new \WP_REST_Response( array( 'ok' => true ), 200 );
	}

	/**
	 * Task: a webhook event. Refreshes the offer here; receipts are polled on document.registered and
	 * receipt.issued_offline by the receipt queue, which listens to masterkasa_webhook_received.
	 *
	 * @param mixed $args The type, receiptId and operationId (from the Action Scheduler task).
	 * @return void
	 */
	public static function process( $args ) {
		$type = is_array( $args ) && isset( $args['type'] ) ? (string) $args['type'] : '';
		Events::log( 'webhook.' . substr( $type, 0, 48 ), array() );
		if ( 0 === strpos( $type, 'billing.offer_' ) && Connection::background_allowed() ) {
			Offer::refresh_quietly();
		}
		/**
		 * A Kasa webhook event after the signature check and deduplication. The name differs from the Action
		 * Scheduler task (Jobs::WEBHOOK): a shared name made process() call itself in a loop.
		 *
		 * @since 0.8.0
		 * @param string              $type Event type (document.registered…).
		 * @param array<string,mixed> $args receiptId, operationId.
		 */
		do_action( 'masterkasa_webhook_received', $type, is_array( $args ) ? $args : array() );
	}
}
