<?php
/**
 * Минимальные функции WordPress для юнит-тестов клиента Kasa и разбора возвратов.
 * HTTP подменяется через $GLOBALS['mk_http'] = callable( $url, $args ): array|WP_Error.
 *
 * @package MasterKasa
 */

// phpcs:ignoreFile -- заглушки для тестов.

if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'MINUTE_IN_SECONDS', 60 );
	define( 'HOUR_IN_SECONDS', 3600 );
	define( 'DAY_IN_SECONDS', 86400 );
}
if ( ! defined( 'MASTERKASA_VERSION' ) ) {
	define( 'MASTERKASA_VERSION', '0.3.0' );
}

$GLOBALS['mk_actions']    = array();
$GLOBALS['mk_transients'] = array();
$GLOBALS['mk_requests']   = array();

class WP_Error {
	private $message;
	private $code;
	public function __construct( $code = '', $message = '' ) {
		$this->code    = $code;
		$this->message = $message;
	}
	public function get_error_code() {
		return $this->code;
	}
	public function get_error_message() {
		return $this->message;
	}
}
function is_wp_error( $v ) {
	return $v instanceof WP_Error;
}
function __( $text, $domain = null ) {
	return $text;
}
function untrailingslashit( $s ) {
	return rtrim( $s, '/\\' );
}
function wp_json_encode( $v ) {
	return json_encode( $v );
}
function wp_parse_url( $url, $component = -1 ) {
	return parse_url( $url, $component );
}
function esc_attr( $v ) {
	return htmlspecialchars( (string) $v, ENT_QUOTES, 'UTF-8' );
}
function esc_html( $v ) {
	return htmlspecialchars( (string) $v, ENT_QUOTES, 'UTF-8' );
}
function is_email( $v ) {
	return false !== filter_var( $v, FILTER_VALIDATE_EMAIL );
}
function do_action( $hook, ...$args ) {
	$GLOBALS['mk_actions'][] = array( $hook, $args );
}
function apply_filters( $hook, $value ) {
	return array_key_exists( $hook, $GLOBALS['mk_filters'] ?? array() ) ? $GLOBALS['mk_filters'][ $hook ] : $value;
}
function absint( $v ) {
	return abs( (int) $v );
}
function get_transient( $k ) {
	return isset( $GLOBALS['mk_transients'][ $k ] ) ? $GLOBALS['mk_transients'][ $k ] : false;
}
function set_transient( $k, $v, $ttl = 0 ) {
	$GLOBALS['mk_transients'][ $k ] = $v;
	return true;
}
function delete_transient( $k ) {
	unset( $GLOBALS['mk_transients'][ $k ] );
	return true;
}
function wp_remote_request( $url, $args ) {
	$GLOBALS['mk_requests'][] = array( $url, $args );
	return call_user_func( $GLOBALS['mk_http'], $url, $args );
}
function wp_remote_retrieve_response_code( $r ) {
	return $r['response']['code'];
}
function wp_remote_retrieve_body( $r ) {
	return $r['body'];
}
function wp_remote_retrieve_header( $r, $name ) {
	$h = array_change_key_case( isset( $r['headers'] ) ? $r['headers'] : array() );
	return isset( $h[ strtolower( $name ) ] ) ? $h[ strtolower( $name ) ] : '';
}

/**
 * Ответ для подмены HTTP.
 *
 * @param int                  $code    Статус.
 * @param mixed                $body    Тело (массив → JSON).
 * @param array<string,string> $headers Заголовки.
 * @return array<string,mixed>
 */
function mk_response( $code, $body = array(), $headers = array() ) {
	return array(
		'response' => array( 'code' => $code ),
		'body'     => is_string( $body ) ? $body : json_encode( $body ),
		'headers'  => $headers,
	);
}

// Опции и $wpdb для блокировок (Jobs::lock) и журнала событий (Events::log) в unit-тестах модуля Billing.
function add_option( $k, $v = '', $deprecated = '', $autoload = null ) {
	if ( array_key_exists( $k, $GLOBALS['mk_options'] ?? array() ) ) {
		return false;
	}
	$GLOBALS['mk_options'][ $k ] = $v;
	return true;
}
function get_option( $k, $default = false ) {
	return array_key_exists( $k, $GLOBALS['mk_options'] ?? array() ) ? $GLOBALS['mk_options'][ $k ] : $default;
}
function update_option( $k, $v, $autoload = null ) {
	$GLOBALS['mk_options'][ $k ] = $v;
	return true;
}
function delete_option( $k ) {
	unset( $GLOBALS['mk_options'][ $k ] );
	return true;
}
$GLOBALS['wpdb'] = new class() {
	/** @var string */
	public $prefix = 'wp_';
	/** @var array<int,array<string,mixed>> */
	public $inserted = array();
	public function insert( $table, $data ) {
		$this->inserted[] = array( $table, $data );
		return 1;
	}
};
