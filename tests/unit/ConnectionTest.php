<?php
/**
 * Стадия 3: клиент Kasa, классификатор ошибок, backoff, подпись вебхука, адрес сайта,
 * возвраты со страниц Kasa (SOURCE_NOT_ALLOWED → access_lost).
 *
 * @package MasterKasa
 */

use MasterKasa\Connect;
use MasterKasa\Connection;
use MasterKasa\Install\Options;
use MasterKasa\Kasa\Client;
use MasterKasa\Kasa\KasaException;
use MasterKasa\Kasa\Totp;
use MasterKasa\Kep\Confirm;
use MasterKasa\Webhook;
use PHPUnit\Framework\TestCase;

/**
 * Без WordPress: HTTP подменяется заглушкой wp_remote_request.
 */
final class ConnectionTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['mk_requests']   = array();
		$GLOBALS['mk_actions']    = array();
		$GLOBALS['mk_transients'] = array();
	}

	/**
	 * Очередь ответов HTTP.
	 *
	 * @param array<int,mixed> $responses Ответы по порядку.
	 */
	private function http( array $responses ) {
		$GLOBALS['mk_http'] = static function () use ( &$responses ) {
			return array_shift( $responses );
		};
	}

	private function headers( $i = 0 ) {
		return $GLOBALS['mk_requests'][ $i ][1]['headers'];
	}

	public function test_headers_idempotency_and_body() {
		$this->http( array( mk_response( 200, array( 'ok' => true ) ) ) );
		$res = ( new Client( 'frp_test_key' ) )->post(
			'/v1/registrars',
			array(
				'body'            => array( 'a' => 1 ),
				'idempotency_key' => str_repeat( 'k', 200 ),
			)
		);
		$this->assertSame( array( 'ok' => true ), $res );
		$h = $this->headers();
		$this->assertSame( 'Bearer frp_test_key', $h['Authorization'] );
		$this->assertSame( 'MasterKasa-WooCommerce/0.3.0', $h['User-Agent'] );
		$this->assertSame( 128, strlen( $h['Idempotency-Key'] ), 'Idempotency-Key не длиннее 128' );
		$this->assertSame( 'application/json', $h['Content-Type'] );
		$this->assertSame( 0, $GLOBALS['mk_requests'][0][1]['redirection'], 'переадресации не выполняются' );
	}

	public function test_query_without_empty_values() {
		$this->http( array( mk_response( 200, array() ) ) );
		( new Client( 'k' ) )->get(
			'/v1/receipts',
			array(
				'a' => 'x y',
				'b' => '',
				'c' => null,
				'd' => 0,
			)
		);
		$this->assertStringEndsWith( '/v1/receipts?a=x%20y&d=0', $GLOBALS['mk_requests'][0][0] );
	}

	public function test_delete_and_patch_send_body() {
		$this->http( array( mk_response( 200, array() ), mk_response( 200, array() ) ) );
		$c = new Client( 'k' );
		$c->delete( '/v1/principals/p/keys/k1', array( 'body' => array( 'reason' => 'rotated' ) ) );
		$c->patch( '/v1/connect/site', array( 'body' => array( 'siteUrl' => 'https://a.example' ) ) );
		$this->assertSame( 'DELETE', $GLOBALS['mk_requests'][0][1]['method'] );
		$this->assertSame( '{"reason":"rotated"}', $GLOBALS['mk_requests'][0][1]['body'] );
		$this->assertSame( 'PATCH', $GLOBALS['mk_requests'][1][1]['method'] );
	}

	public function test_mfa_retry_once_with_fresh_token() {
		$this->http(
			array(
				mk_response( 403, array( 'code' => 'FORBIDDEN', 'message' => 'Потрібне підтвердження MFA' ) ),
				mk_response( 201, array( 'apiKey' => 'x' ) ),
			)
		);
		$calls = array();
		$mfa   = static function ( $force ) use ( &$calls ) {
			$calls[] = $force;
			return $force ? 'fresh' : 'cached';
		};
		$res   = ( new Client( 'k', $mfa ) )->post( '/v1/registrars/1/keys', array( 'body' => array() ) );
		$this->assertSame( 'x', $res['apiKey'] );
		$this->assertSame( array( false, true ), $calls );
		$this->assertSame( 'cached', $this->headers( 0 )['x-mfa-token'] );
		$this->assertSame( 'fresh', $this->headers( 1 )['x-mfa-token'] );
	}

	public function test_get_has_no_mfa() {
		$this->http( array( mk_response( 200, array() ) ) );
		( new Client( 'k', static function () {
			throw new RuntimeException( 'MFA не нужен для GET' );
		} ) )->get( '/v1/tenant' );
		$this->assertArrayNotHasKey( 'x-mfa-token', $this->headers() );
	}

	public function test_202_is_accepted() {
		$this->http( array( mk_response( 202, array( 'operationId' => 'op1', 'pollAfterMs' => 1000 ) ) ) );
		$res = ( new Client( 'k' ) )->post( '/v1/receipts', array( 'body' => array() ) );
		$this->assertTrue( $res['accepted'] );
		$this->assertSame( 'op1', $res['operationId'] );
	}

	public function test_error_fields() {
		$this->http(
			array(
				mk_response(
					429,
					array(
						'code'      => 'RATE_LIMITED',
						'message'   => 'too many',
						'retryable' => true,
						'details'   => array( 'retryAfterSeconds' => 99 ),
						'technical' => array( 'operationId' => 'op-t' ),
						'retry'     => array( 'allowed' => true ),
						'user'      => array(
							'message'  => 'Що сталося.',
							'whatToDo' => 'Що робити.',
						),
					),
					array(
						'x-correlation-id' => 'corr-1',
						'Retry-After'      => '120',
					)
				),
			)
		);
		try {
			( new Client( 'k' ) )->get( '/v1/tenant' );
			$this->fail( 'нет исключения' );
		} catch ( KasaException $e ) {
			$this->assertSame( 429, $e->status );
			$this->assertSame( 'RATE_LIMITED', $e->error_code );
			$this->assertSame( 'retry', $e->action, 'без action в ответе: retryable → retry' );
			$this->assertSame( 'corr-1', $e->correlation_id );
			$this->assertSame( 120, $e->retry_after, 'заголовок Retry-After главнее details' );
			$this->assertSame( 'op-t', $e->operation_id, 'operationId из technical' );
			$this->assertSame( array( 'allowed' => true ), $e->retry );
			$this->assertSame( 'Що сталося. Що робити.', $e->merchant_message() );
			$this->assertSame( 120, $e->next_delay( 1 ) );
		}
		$this->assertSame( 'masterkasa_kasa_call', $GLOBALS['mk_actions'][0][0] );
		$log = $GLOBALS['mk_actions'][0][1][0];
		$this->assertSame( array( 'method', 'path', 'ms', 'status', 'code', 'action', 'correlationId', 'key' ), array_keys( $log ), 'журнал без тел и ключей' );
	}

	public function test_correlation_id_from_body() {
		$this->http( array( mk_response( 422, array( 'code' => 'VALIDATION_ERROR', 'message' => 'x', 'correlationId' => 'body-corr' ) ) ) );
		try {
			( new Client( 'k' ) )->get( '/v1/tenant' );
		} catch ( KasaException $e ) {
			$this->assertSame( 'body-corr', $e->correlation_id );
			$this->assertSame( 'Kasa returned an error VALIDATION_ERROR (request body-corr).', $e->merchant_message() );
		}
	}

	public function test_network_error() {
		$this->http( array( new WP_Error( 'http_request_failed', 'cURL error 28' ) ) );
		try {
			( new Client( 'k' ) )->get( '/v1/tenant' );
		} catch ( KasaException $e ) {
			$this->assertSame( 0, $e->status );
			$this->assertSame( 'network', $e->classify() );
			$this->assertStringNotContainsString( 'cURL', $e->merchant_message(), 'технический текст WP на экран не попадает' );
		}
	}

	/**
	 * 3xx — KASA_API_URL_MOVED, action fix: адрес меняет администратор в wp-config.php.
	 * Не повтор: адрес Kasa сменился, повтор ничего не даст.
	 */
	public function test_redirect_is_fix() {
		$this->http( array( mk_response( 301, '', array( 'location' => 'https://new.example' ) ) ) );
		try {
			( new Client( 'k' ) )->get( '/v1/tenant' );
		} catch ( KasaException $e ) {
			$this->assertSame( 'KASA_API_URL_MOVED', $e->error_code );
			$this->assertSame( 'fix', $e->action );
			$this->assertSame( array( 'location' => 'https://new.example' ), $e->details );
		}
	}

	/**
	 * SOURCE_NOT_ALLOWED у публичного ключа сайта — отозванный ключ, а не временный сбой;
	 * повтор ведёт к блокировке IP.
	 */
	public function test_classify() {
		$this->assertSame( 'access_lost', ( new KasaException( 403, 'SOURCE_NOT_ALLOWED', 'x', 'fix' ) )->classify() );
		$admin           = new KasaException( 401, 'UNAUTHORIZED', 'x' );
		$admin->key_role = 'admin';
		$this->assertSame( 'access_lost', $admin->classify() );
		$reg           = new KasaException( 401, 'UNAUTHORIZED', 'x' );
		$reg->key_role = 'register';
		$this->assertSame( 'fix', $reg->classify() );
		$this->assertSame( 'reconcile', ( new KasaException( 409, 'RECEIPT_ID_EXISTS', 'x', 'stop' ) )->classify() );
		$this->assertSame( 'reconcile', ( new KasaException( 500, 'OUTCOME_UNKNOWN', 'x' ) )->classify() );
		$this->assertSame( 'reconcile', ( new KasaException( 409, 'NEEDS_RECONCILIATION', 'x' ) )->classify() );
		$this->assertSame( 'network', ( new KasaException( 0, 'NETWORK', 'x' ) )->classify() );
		$this->assertSame( 'stop', ( new KasaException( 402, 'BILLING_INSUFFICIENT_FUNDS', 'x', 'stop' ) )->classify() );
		$this->assertSame( 'retry', ( new KasaException( 503, 'X', 'x' ) )->classify() );
	}

	public function test_access_lost_signal_only_for_admin_key() {
		$this->http( array( mk_response( 403, array( 'code' => 'SOURCE_NOT_ALLOWED' ) ), mk_response( 403, array( 'code' => 'SOURCE_NOT_ALLOWED' ) ) ) );
		foreach ( array( 'admin', 'register' ) as $role ) {
			try {
				( new Client( 'k', null, $role ) )->get( '/v1/tenant' );
			} catch ( KasaException $e ) {
				unset( $e );
			}
		}
		$hooks = array_column( $GLOBALS['mk_actions'], 0 );
		$this->assertSame( array( 'masterkasa_kasa_call', 'masterkasa_access_lost', 'masterkasa_kasa_call' ), $hooks );
	}

	public function test_backoff() {
		$this->assertSame( 60, KasaException::backoff_seconds( 1 ) );
		$this->assertSame( 300, KasaException::backoff_seconds( 3 ) );
		$this->assertSame( 3600, KasaException::backoff_seconds( 50 ) );
		$this->assertSame( 86400, KasaException::MAX_RETRY_WINDOW );
	}

	public function test_retry_after() {
		$this->assertSame( 30, KasaException::parse_retry_after( '30', null ) );
		$this->assertSame( 60, KasaException::parse_retry_after( gmdate( 'D, d M Y H:i:s', 1000060 ) . ' GMT', null, 1000000 ) );
		$this->assertSame( 1800, KasaException::parse_retry_after( '', array( 'retryAfterSeconds' => 1800 ) ) );
		$this->assertNull( KasaException::parse_retry_after( '', null ) );
	}

	public function test_webhook_signature() {
		$body = json_encode(
			array(
				'eventType' => 'document.registered',
				'receiptId' => 'r1',
			)
		);
		$now  = 1800000000;
		$sign = static function ( $b, $secret, $t ) {
			return 't=' . $t . ',v1=' . hash_hmac( 'sha256', $t . '.' . $b, $secret );
		};
		$this->assertTrue( Webhook::verify( $sign( $body, 'whsec_x', $now ), $body, 'whsec_x', $now ) );
		$this->assertFalse( Webhook::verify( $sign( $body, 'whsec_y', $now ), $body, 'whsec_x', $now ), 'чужой секрет' );
		$this->assertFalse( Webhook::verify( $sign( $body, 'whsec_x', $now ), $body . ' ', 'whsec_x', $now ), 'изменённое тело' );
		$this->assertFalse( Webhook::verify( $sign( $body, 'whsec_x', $now - 301 ), $body, 'whsec_x', $now ), 'метка старше 300 с' );
		$this->assertTrue( Webhook::verify( $sign( $body, 'whsec_x', $now - 300 ), $body, 'whsec_x', $now ), 'ровно 300 с — ещё в окне' );
		$this->assertFalse( Webhook::verify( '', $body, 'whsec_x', $now ) );
		$this->assertFalse( Webhook::verify( $sign( $body, '', $now ), $body, '', $now ), 'пустой секрет' );
	}

	public function test_webhook_public_url() {
		$this->assertSame( 'not_https', Webhook::public_url_problem( 'http://shop.example/wp-json/x' ) );
		$this->assertSame( 'private_host', Webhook::public_url_problem( 'https://localhost/wp-json/x' ) );
		$this->assertSame( 'private_host', Webhook::public_url_problem( 'https://192.168.1.10/wp-json/x' ) );
		$this->assertSame( 'private_host', Webhook::public_url_problem( 'https://100.64.0.1/wp-json/x' ) );
		$this->assertSame( 'private_host', Webhook::public_url_problem( 'https://100.127.255.254/wp-json/x' ) );
		$this->assertFalse( Webhook::is_shared_address( '100.128.0.1' ) );
		$this->assertFalse( Webhook::is_shared_address( '100.63.255.255' ) );
		$this->assertFalse( Webhook::is_shared_address( '2001:db8::1' ) );
		$this->assertSame( 'private_host', Webhook::public_url_problem( 'https://100.64.0.1/x' ) );
		$this->assertNull( Webhook::public_url_problem( 'https://8.8.8.8/wp-json/x' ) );
	}

	public function test_normalize_site_url() {
		$this->assertSame( 'https://shop.example', Connection::normalize_site_url( 'https://Shop.Example/' ) );
		$this->assertSame( 'https://shop.example/store', Connection::normalize_site_url( 'https://shop.example/store//' ) );
		$this->assertSame( 'https://shop.example:8443', Connection::normalize_site_url( 'https://shop.example:8443' ) );
		$this->assertSame( 'https://shop.example', Connection::normalize_site_url( 'https://shop.example:443' ) );
		$this->assertSame( 'http://localhost:8888', Connection::normalize_site_url( 'http://localhost:8888/' ) );
		$this->assertSame( 'http://shop.localhost', Connection::normalize_site_url( 'http://shop.localhost' ) );
		$this->assertNull( Connection::normalize_site_url( 'http://shop.example' ), 'http — только loopback' );
		$this->assertNull( Connection::normalize_site_url( 'https://u:p@shop.example' ), 'логин и пароль' );
		$this->assertNull( Connection::normalize_site_url( 'https://shop.example/#x' ), '#' );
		$this->assertNull( Connection::normalize_site_url( 'ftp://shop.example' ) );
		$this->assertNull( Connection::normalize_site_url( '' ) );
	}

	public function test_confirm_outcome() {
		$this->assertSame( 'signed', Confirm::outcome( array( 'kep' => 'signed' ) ) );
		$this->assertSame( 'confirmed', Confirm::outcome( array( 'kep' => 'confirmed' ) ) );
		$this->assertSame(
			'credential',
			Confirm::outcome(
				array(
					'kep'        => 'signed',
					'credential' => 'connected',
				)
			)
		);
		$this->assertSame( 'credential', Confirm::outcome( array( 'credential' => 'rotated' ) ) );
		$this->assertSame( 'none', Confirm::outcome( array( 'kep' => 'other' ) ) );
		$this->assertSame( 'none', Confirm::outcome( array() ) );
	}

	public function test_take_checks_state_and_burns_it() {
		set_transient(
			Options::CONNECT_TRANSIENT_PREFIX . 7,
			array(
				'state'  => 'abc',
				'intent' => 'confirm',
			)
		);
		try {
			Connect::take( 7, array( 'state' => 'other' ) );
			$this->fail( 'чужой state принят' );
		} catch ( KasaException $e ) {
			$this->assertSame( 'CONNECT_STATE_INVALID', $e->error_code );
		}
		$this->assertSame( 'confirm', Connect::take( 7, array( 'state' => 'abc' ) )['intent'] );
		try {
			Connect::take( 7, array( 'state' => 'abc' ) );
			$this->fail( 'повторный возврат с тем же state принят' );
		} catch ( KasaException $e ) {
			$this->assertSame( 'CONNECT_STATE_INVALID', $e->error_code );
		}
	}

	public function test_take_cancelled() {
		set_transient( Options::CONNECT_TRANSIENT_PREFIX . 8, array( 'state' => 's' ) );
		try {
			Connect::take(
				8,
				array(
					'state' => 's',
					'error' => 'access_denied',
				)
			);
			$this->fail( 'отмена не распознана' );
		} catch ( KasaException $e ) {
			$this->assertSame( 'CONNECT_CANCELLED', $e->error_code );
			$this->assertSame( 'Cancelled on the Kasa page.', $e->merchant_message() );
		}
	}

	public function test_offer_accepted_without_code() {
		$this->assertTrue(
			Connect::offer_accepted(
				array(
					'offer' => 'accepted',
					'state' => 's',
				)
			)
		);
		$this->assertFalse( Connect::offer_accepted( array( 'code' => 'x' ) ) );
	}

	public function test_key_id_from_api_key() {
		$this->assertSame( '0a1b2c3d', Client::key_id( 'frp_live_0a1b2c3d_' . str_repeat( 'f', 48 ) ) );
		$this->assertSame( '0a1b2c3d', Client::key_id( 'fr_test_0a1b2c3d_' . str_repeat( '0', 48 ) ) );
		$this->assertNull( Client::key_id( 'frp_live_short' ) );
	}

	public function test_base32_without_padding_and_with_spaces() {
		$this->assertSame( '12345', Totp::base32_decode( 'GEZD GNBV' ) );
	}
}
