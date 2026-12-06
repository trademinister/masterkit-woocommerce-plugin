<?php
/**
 * HTTP client of MasterKit Kasa on top of wp_remote_request.
 *
 * The address is the MASTERKASA_API_URL constant in wp-config.php, https://kasa-api.masterkit.ua by
 * default. Redirects are not followed (a different address is an error, not a silent move). Keys and
 * request bodies are not logged.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Kasa;

defined( 'ABSPATH' ) || exit;

/*
 * Exception texts are not printed directly: the screen shows them through esc_html().
 */
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * Requests to Kasa with one key.
 */
final class Client {

	/** Default Kasa address. */
	const DEFAULT_URL = 'https://kasa-api.masterkit.ua';

	/**
	 * API key (Bearer) or null for requests without a key (code exchange, /health/live).
	 *
	 * @var string|null
	 */
	private $api_key;

	/**
	 * Source of the MFA token for mutating requests: callable( bool $force ): string.
	 *
	 * @var callable|null
	 */
	private $mfa;

	/**
	 * Whose key it is: admin | register | none (for classifying refusals).
	 *
	 * @var string
	 */
	private $role;

	/**
	 * Constructor.
	 *
	 * @param string|null   $api_key Kasa key.
	 * @param callable|null $mfa     Source of x-mfa-token.
	 * @param string        $role    One of admin | register | none; admin by default if there is a key.
	 */
	public function __construct( $api_key = null, $mfa = null, $role = null ) {
		$this->api_key = $api_key;
		$this->mfa     = $mfa;
		$this->role    = null !== $role ? (string) $role : ( null === $api_key ? 'none' : 'admin' );
	}

	/**
	 * Kasa address without a trailing slash.
	 *
	 * @return string
	 */
	public static function base_url() {
		$url = defined( 'MASTERKASA_API_URL' ) && is_string( MASTERKASA_API_URL ) && '' !== MASTERKASA_API_URL ? MASTERKASA_API_URL : self::DEFAULT_URL;
		return untrailingslashit( $url );
	}

	/**
	 * GET → decoded JSON.
	 *
	 * @param string               $path  Path.
	 * @param array<string,scalar> $query Parameters; empty values are not sent.
	 * @return array<string,mixed>
	 */
	public function get( $path, array $query = array() ) {
		return $this->request( 'GET', $path, array( 'query' => $query ) );
	}

	/**
	 * POST. A 202 response is returned as [ 'accepted' => true, 'operationId', 'pollAfterMs', … ].
	 *
	 * @param string              $path    Path.
	 * @param array<string,mixed> $options body, idempotency_key, timeout.
	 * @return array<string,mixed>
	 */
	public function post( $path, array $options = array() ) {
		return $this->request( 'POST', $path, $options );
	}

	/**
	 * PATCH request.
	 *
	 * @param string              $path    Path.
	 * @param array<string,mixed> $options body, timeout.
	 * @return array<string,mixed>
	 */
	public function patch( $path, array $options = array() ) {
		return $this->request( 'PATCH', $path, $options );
	}

	/**
	 * PUT (replacing the tax groups of a register).
	 *
	 * @param string              $path    Path.
	 * @param array<string,mixed> $options body, idempotency_key, timeout.
	 * @return array<string,mixed>
	 */
	public function put( $path, array $options = array() ) {
		return $this->request( 'PUT', $path, $options );
	}

	/**
	 * DELETE; the body is sent if given (DELETE /v1/principals/:id/keys/:keyId { reason }).
	 *
	 * @param string              $path    Path.
	 * @param array<string,mixed> $options body, timeout.
	 * @return array<string,mixed>
	 */
	public function delete( $path, array $options = array() ) {
		return $this->request( 'DELETE', $path, $options );
	}

	/**
	 * Text form (receipt tape).
	 *
	 * @param string               $path  Path.
	 * @param array<string,scalar> $query Parameters.
	 * @return string
	 * @throws KasaException Kasa or network error.
	 */
	public function text( $path, array $query = array() ) {
		$response = $this->send( 'GET', $path, array( 'query' => $query ), null, 'text/plain' );
		return (string) wp_remote_retrieve_body( $response );
	}

	/**
	 * Binary response (receipt QR): body and headers.
	 *
	 * @param string               $path   Path.
	 * @param array<string,scalar> $query  Parameters.
	 * @param string               $accept Accept.
	 * @return array{body:string,headers:array<string,mixed>}
	 * @throws KasaException Kasa or network error.
	 */
	public function binary( $path, array $query, $accept ) {
		$response = $this->send( 'GET', $path, array( 'query' => $query ), null, $accept );
		$headers  = wp_remote_retrieve_headers( $response );
		return array(
			'body'    => (string) wp_remote_retrieve_body( $response ),
			'headers' => is_object( $headers ) ? $headers->getAll() : (array) $headers,
		);
	}

	/**
	 * Request; a mutating request with an MFA source carries x-mfa-token and is repeated once with a fresh
	 * token after a 403 "MFA" refusal.
	 *
	 * @param string              $method  Method.
	 * @param string              $path    Path.
	 * @param array<string,mixed> $options body, query, idempotency_key, timeout.
	 * @return array<string,mixed>
	 * @throws KasaException Kasa or network error.
	 */
	public function request( $method, $path, array $options = array() ) {
		$mutating = 'GET' !== $method;
		$token    = ( $mutating && $this->mfa ) ? call_user_func( $this->mfa, false ) : null;
		try {
			return $this->decode( $this->send( $method, $path, $options, $token, 'application/json' ) );
		} catch ( KasaException $e ) {
			if ( $mutating && $this->mfa && self::is_mfa_rejection( $e ) ) {
				$fresh = call_user_func( $this->mfa, true );
				return $this->decode( $this->send( $method, $path, $options, $fresh, 'application/json' ) );
			}
			throw $e;
		}
	}

	/**
	 * Kasa refused because there is no fresh MFA confirmation.
	 *
	 * @param KasaException $e Error.
	 * @return bool
	 */
	public static function is_mfa_rejection( KasaException $e ) {
		return 403 === $e->status && 1 === preg_match( '/MFA/i', $e->error_code . ' ' . $e->getMessage() );
	}

	/**
	 * Request URL: empty query parameters are not sent.
	 *
	 * @param string                    $path  Path.
	 * @param array<string,scalar|null> $query Parameters.
	 * @return string
	 */
	public static function url( $path, array $query = array() ) {
		$url   = self::base_url() . '/' . ltrim( $path, '/' );
		$query = array_filter(
			$query,
			static function ( $v ) {
				return null !== $v && '' !== $v && false !== $v;
			}
		);
		if ( $query ) {
			$url .= ( false === strpos( $url, '?' ) ? '?' : '&' ) . http_build_query( array_map( 'strval', $query ), '', '&', PHP_QUERY_RFC3986 );
		}
		return $url;
	}

	/**
	 * Sending and error handling. Every call is written to the plugin log (the masterkasa_kasa_call
	 * action): method, path, status, code, action, correlationId, duration; no bodies, keys or tokens.
	 *
	 * @param string              $method  Method.
	 * @param string              $path    Path.
	 * @param array<string,mixed> $options Request options.
	 * @param string|null         $mfa     x-mfa-token.
	 * @param string              $accept  The Accept header.
	 * @return array<string,mixed> Response of wp_remote_request.
	 * @throws KasaException Kasa or network error.
	 */
	private function send( $method, $path, array $options, $mfa, $accept ) {
		$url     = self::url( $path, isset( $options['query'] ) && is_array( $options['query'] ) ? $options['query'] : array() );
		$headers = array(
			'Accept'     => $accept,
			'User-Agent' => 'MasterKasa-WooCommerce/' . MASTERKASA_VERSION,
		);
		if ( null !== $this->api_key ) {
			$headers['Authorization'] = 'Bearer ' . $this->api_key;
		}
		if ( null !== $mfa ) {
			$headers['x-mfa-token'] = $mfa;
		}
		if ( ! empty( $options['idempotency_key'] ) ) {
			$headers['Idempotency-Key'] = substr( (string) $options['idempotency_key'], 0, 128 );
		}
		$args = array(
			'method'      => $method,
			'headers'     => $headers,
			'timeout'     => isset( $options['timeout'] ) ? (int) $options['timeout'] : 20,
			'redirection' => 0,
		);
		// The WordPress cURL transport sends a POST without a body as application/x-www-form-urlencoded, while Kasa
		// accepts that type only on /connect/* and answers 415 UNSUPPORTED_MEDIA_TYPE (public-link). The route does not
		// read the empty JSON object.
		if ( 'POST' === $method && ! array_key_exists( 'body', $options ) ) {
			$options['body'] = new \stdClass();
		}
		if ( array_key_exists( 'body', $options ) ) {
			$headers['Content-Type'] = 'application/json';
			$args['headers']         = $headers;
			$args['body']            = wp_json_encode( $options['body'] );
		}

		$started  = microtime( true );
		$response = wp_remote_request( $url, $args );
		$log      = array(
			'method' => $method,
			'path'   => '/' . ltrim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' ),
			'ms'     => (int) round( ( microtime( true ) - $started ) * 1000 ),
		);
		if ( is_wp_error( $response ) ) {
			$e           = new KasaException( 0, 'NETWORK', $response->get_error_message(), 'retry' );
			$e->key_role = $this->role;
			$this->report( $log + array( 'status' => 0 ), $e );
			throw $e;
		}
		$status      = (int) wp_remote_retrieve_response_code( $response );
		$correlation = wp_remote_retrieve_header( $response, 'x-correlation-id' );
		$correlation = is_array( $correlation ) ? (string) reset( $correlation ) : (string) $correlation;
		if ( $status >= 300 && $status < 400 ) {
			// The administrator changes the Kasa address in wp-config.php (MASTERKASA_API_URL): an automatic retry is useless.
			$e                 = new KasaException( $status, 'KASA_API_URL_MOVED', 'Kasa API address has moved', 'fix', array( 'location' => (string) wp_remote_retrieve_header( $response, 'location' ) ) );
			$e->key_role       = $this->role;
			$e->correlation_id = '' !== $correlation ? $correlation : null;
			$this->report( $log + array( 'status' => $status ), $e );
			throw $e;
		}
		if ( $status >= 400 || 0 === $status ) {
			$data      = json_decode( (string) wp_remote_retrieve_body( $response ), true );
			$data      = is_array( $data ) ? $data : array();
			$technical = isset( $data['technical'] ) && is_array( $data['technical'] ) ? $data['technical'] : array();
			$details   = isset( $data['details'] ) ? $data['details'] : null;
			$retryable = ! empty( $data['retryable'] );
			$operation = null;
			foreach ( array( $data, $technical ) as $src ) {
				if ( null === $operation && isset( $src['operationId'] ) && is_string( $src['operationId'] ) ) {
					$operation = $src['operationId'];
				}
			}
			$e = new KasaException(
				$status,
				isset( $data['code'] ) && is_string( $data['code'] ) ? $data['code'] : 'HTTP_' . $status,
				isset( $data['message'] ) && is_string( $data['message'] ) ? $data['message'] : 'Kasa error',
				isset( $data['action'] ) && is_string( $data['action'] ) ? $data['action'] : KasaException::infer_action( $status, $retryable ),
				$details,
				self::user_text( isset( $data['user'] ) ? $data['user'] : null ),
				$operation
			);
			if ( '' === $correlation && isset( $data['correlationId'] ) && is_string( $data['correlationId'] ) ) {
				$correlation = $data['correlationId'];
			}
			$e->correlation_id = '' !== $correlation ? $correlation : null;
			$e->retryable      = $retryable;
			$e->retry          = isset( $data['retry'] ) && is_array( $data['retry'] ) ? $data['retry'] : null;
			$e->retry_after    = KasaException::parse_retry_after( wp_remote_retrieve_header( $response, 'retry-after' ), $details );
			$e->key_role       = $this->role;
			$this->report( $log + array( 'status' => $status ), $e );
			throw $e;
		}
		$this->report(
			$log + array(
				'status'        => $status,
				'correlationId' => '' !== $correlation ? $correlation : null,
			),
			null
		);
		return $response;
	}

	/**
	 * Log the call and signal lost access (Connection listens to it).
	 *
	 * @param array<string,mixed> $log Method, path, status, duration.
	 * @param KasaException|null  $e   Error.
	 * @return void
	 */
	private function report( array $log, $e ) {
		if ( $e ) {
			$log['code']          = $e->error_code;
			$log['action']        = $e->classify();
			$log['correlationId'] = $e->correlation_id;
		}
		$log['key'] = $this->role;
		/**
		 * A Kasa call has finished: method, path, status, code, action, correlationId, duration. No bodies or
		 * keys.
		 *
		 * @since 0.3.0
		 * @param array<string,mixed> $log Call details.
		 */
		do_action( 'masterkasa_kasa_call', $log );
		if ( $e && 'access_lost' === $e->classify() && 'admin' === $this->role ) {
			/**
			 * Kasa rejected the administrator key: background calls with this key stop.
			 *
			 * @since 0.3.0
			 * @param KasaException $e Error.
			 */
			do_action( 'masterkasa_access_lost', $e );
		}
	}

	/**
	 * JSON response body; a 202 is marked as an accepted command.
	 *
	 * @param array<string,mixed> $response Response of wp_remote_request.
	 * @return array<string,mixed>
	 */
	private function decode( $response ) {
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$data = is_array( $data ) ? $data : array();
		if ( 202 === (int) wp_remote_retrieve_response_code( $response ) ) {
			$data['accepted'] = true;
		}
		return $data;
	}

	/**
	 * "What happened. What to do." from the user field of the response.
	 *
	 * @param mixed $user The user field.
	 * @return string|null
	 */
	private static function user_text( $user ) {
		if ( ! is_array( $user ) || empty( $user['message'] ) || ! is_string( $user['message'] ) ) {
			return null;
		}
		$text = $user['message'];
		if ( ! empty( $user['whatToDo'] ) && is_string( $user['whatToDo'] ) ) {
			$text .= ' ' . $user['whatToDo'];
		}
		return $text;
	}

	/**
	 * Key ID (keyId) from a key such as frp_live_<8 hex>_<48 hex>.
	 *
	 * @param string $api_key Key.
	 * @return string|null
	 */
	public static function key_id( $api_key ) {
		return 1 === preg_match( '/^frp?_(?:test|live)_([0-9a-f]{8})_[0-9a-f]{48}$/', (string) $api_key, $m ) ? $m[1] : null;
	}
}
