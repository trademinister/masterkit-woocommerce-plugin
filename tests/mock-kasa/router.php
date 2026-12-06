<?php
/**
 * Мок MasterKit Kasa для проверки плагина на стенде (php -S … router.php).
 *
 * Повторяет то, что нужно плагину, с проверками протокола по коду Kasa
 * (Kasa API: connect, KEP, site and public access):
 *  - GET /connect (intent=connect|offer) → 302 с code или offer=accepted (почту и код из письма мок пропускает);
 *  - POST /v1/connect/token: код одноразовый, sha256(codeVerifier) = challenge, тот же redirectUri;
 *    повторный обмен того же кода в 60 с, если выданный ключ не использован (REEXCHANGE_WINDOW_SEC);
 *    переподключение (created:false) отзывает ключи администратора и касс, сбрасывает TOTP;
 *  - POST /v1/auth/mfa/enroll | verify: TOTP RFC 6238 (шаг ±1), повтор шага — 409 MFA_CODE_REPLAY;
 *  - POST /v1/kep/challenges, GET /connect/confirm (сразу 302 с kep=signed или kep=confirmed);
 *  - POST /v1/connect/disconnect (strict, MFA, kep), PATCH /v1/connect/site;
 *  - GET|POST|DELETE /v1/webhooks (только https); GET /v1/principals, POST|DELETE …/keys;
 *  - GET /v1/tenant, GET /v1/billing (блок offer), GET /v1/registrars, GET|POST /v1/registrars/:fn/keys;
 *  - POST /v1/registrars (local, одна на организацию), POST /v1/receipts, POST /v1/receipts/:id/return (идемпотентность по хешу тела, replay, отказ смены сохраняется), GET /v1/operations/:id, POST /v1/operations/:id/retry, GET /v1/receipts/:id, POST /v1/receipts/:id/public-link, GET /v1/receipts/:id/text; флаги /mock/flags;
 *  - GET /health/live.
 * Отозванный или неизвестный ключ frp_ → 403 SOURCE_NOT_ALLOWED; десятая неудача за 10 минут →
 * 429 RATE_LIMITED с Retry-After (блок адреса на 30 минут).
 * Управление для e2e: POST /mock/pin {pinned}, /mock/offer {required,restricted}, /mock/revoke-admin, /mock/site {site},
 * GET /mock/log, /mock/state.
 * Состояние — JSON-файл (MOCK_KASA_STATE). Не для production.
 *
 * @package MasterKasa
 */

// phpcs:ignoreFile -- тестовый сервер вне плагина.

$state_file = getenv( 'MOCK_KASA_STATE' ) ?: __DIR__ . '/state.json';
$state      = is_readable( $state_file ) ? json_decode( (string) file_get_contents( $state_file ), true ) : array();
$state      = is_array( $state ) ? $state : array();
$state     += array(
	'principals' => array(),
	'codes'      => array(),
	'tenant'     => null,
	'keys'       => array(),
	'secret'     => null,
	'last_step'  => null,
	'mfa_token'  => null,
	'registrar'  => null,
	'receipts'   => array(),
	'docs'       => array(),
	'commands'   => array(),
	'ops'        => array(),
	'flags'      => array(),
	'challenges' => array(),
	'webhooks'   => array(),
	'pinned'     => false,
	'offer'      => array( 'required' => false, 'restricted' => false ),
	'fails'      => array(),
	'blocked'    => 0,
	'log'        => array(),
);

$method = $_SERVER['REQUEST_METHOD'];
$path   = parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH );
$raw    = (string) file_get_contents( 'php://input' );
$body   = json_decode( $raw, true );
$body   = is_array( $body ) ? $body : array();
$auth   = isset( $_SERVER['HTTP_AUTHORIZATION'] ) ? preg_replace( '/^Bearer\s+/', '', $_SERVER['HTTP_AUTHORIZATION'] ) : '';
$mfa    = isset( $_SERVER['HTTP_X_MFA_TOKEN'] ) ? $_SERVER['HTTP_X_MFA_TOKEN'] : '';
$idem   = isset( $_SERVER['HTTP_IDEMPOTENCY_KEY'] ) ? $_SERVER['HTTP_IDEMPOTENCY_KEY'] : '';
$cid    = 'mock-' . bin2hex( random_bytes( 4 ) );
$me     = null; // Ключ запроса (запись из $state['keys']).

header( 'x-correlation-id: ' . $cid );

$state += array( 'creds' => array(), 'cabinet' => null, 'points' => array(), 'forms' => array(), 'regs' => array(), 'shifts' => array() );
function mk_flag( $name ) {
	global $state;
	return ! empty( $state['flags'][ $name ] );
}
function mk_log( $extra = '' ) {
	global $state, $method, $path, $mfa, $me;
	$state['log'][] = trim( $method . ' ' . $path . ( $mfa ? ' [mfa]' : '' ) . ( $me ? ' [' . $me['role'] . ']' : '' ) . ' ' . $extra );
}
function mk_save() {
	global $state, $state_file;
	file_put_contents( $state_file, json_encode( $state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
}
function mk_json( $status, $data, $headers = array() ) {
	mk_log( (string) $status );
	mk_save();
	http_response_code( $status );
	header( 'content-type: application/json' );
	foreach ( $headers as $k => $v ) {
		header( $k . ': ' . $v );
	}
	echo json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	exit;
}
function mk_error( $status, $code, $message, $details = null, $action = null, $headers = array() ) {
	global $cid;
	$data = array( 'code' => $code, 'message' => $message, 'correlationId' => $cid, 'user' => array( 'message' => 'Mock: ' . $message, 'whatToDo' => null ) );
	if ( null !== $details ) {
		$data['details'] = $details;
	}
	if ( null !== $action ) {
		$data['action'] = $action;
	}
	mk_json( $status, $data, $headers );
}
function mk_b64url( $bytes ) {
	return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' );
}
function mk_uuid() {
	$h = bin2hex( random_bytes( 16 ) );
	return substr( $h, 0, 8 ) . '-' . substr( $h, 8, 4 ) . '-4' . substr( $h, 13, 3 ) . '-a' . substr( $h, 17, 3 ) . '-' . substr( $h, 20, 12 );
}
function mk_loopback( $host ) {
	return in_array( $host, array( 'localhost', '127.0.0.1', '[::1]' ), true ) || substr( $host, -10 ) === '.localhost';
}
function mk_origin( $url ) {
	$p = parse_url( (string) $url );
	return strtolower( ( $p['scheme'] ?? '' ) . '://' . ( $p['host'] ?? '' ) . ( isset( $p['port'] ) ? ':' . $p['port'] : '' ) );
}
// normalizeSiteUrl.
function mk_site( $v ) {
	$p = is_string( $v ) ? parse_url( $v ) : false;
	if ( ! $p || empty( $p['scheme'] ) || empty( $p['host'] ) || isset( $p['user'] ) || false !== strpos( $v, '#' ) ) {
		return null;
	}
	if ( 'https' !== $p['scheme'] && ! ( 'http' === $p['scheme'] && mk_loopback( $p['host'] ) ) ) {
		return null;
	}
	return strtolower( $p['scheme'] . '://' . $p['host'] ) . ( isset( $p['port'] ) ? ':' . $p['port'] : '' ) . rtrim( $p['path'] ?? '', '/' );
}
// Независимая от плагина реализация RFC 6238 (SHA1, 6 цифр).
function mk_totp( $secret, $step ) {
	$alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
	$bin      = '';
	foreach ( str_split( $secret ) as $c ) {
		$bin .= str_pad( decbin( strpos( $alphabet, $c ) ), 5, '0', STR_PAD_LEFT );
	}
	$key = '';
	foreach ( str_split( $bin, 8 ) as $byte ) {
		if ( strlen( $byte ) === 8 ) {
			$key .= chr( bindec( $byte ) );
		}
	}
	$h = hash_hmac( 'sha1', pack( 'J', $step ), $key, true );
	$o = ord( $h[19] ) & 15;
	$n = unpack( 'N', substr( $h, $o, 4 ) )[1] & 0x7FFFFFFF;
	return sprintf( '%06d', $n % 1000000 );
}
function mk_new_key( $role, $principal, $label ) {
	global $state;
	$id                    = bin2hex( random_bytes( 4 ) );
	$key                   = 'frp_test_' . $id . '_' . bin2hex( random_bytes( 24 ) );
	$state['keys'][ $key ] = array( 'keyId' => $id, 'role' => $role, 'principal' => $principal, 'label' => $label, 'revoked' => false, 'used' => false, 'created' => gmdate( 'c' ), 'expires' => gmdate( 'c', time() + 365 * 86400 ) );
	return $key;
}
function mk_revoke_role( $roles ) {
	global $state;
	foreach ( $state['keys'] as $k => $v ) {
		if ( in_array( $v['role'], $roles, true ) ) {
			$state['keys'][ $k ]['revoked'] = true;
		}
	}
	$state['mfa_token'] = null;
}
// неизвестный/отозванный ключ frp_ → 403 SOURCE_NOT_ALLOWED; 10 неудач за 10 мин → блок 30 мин.
function mk_auth( $role = null ) {
	global $auth, $state, $me;
	if ( $state['blocked'] > time() ) {
		mk_error( 429, 'RATE_LIMITED', 'Забагато невдалих спроб з цієї адреси', array( 'retryAfterSeconds' => $state['blocked'] - time() ), 'retry', array( 'retry-after' => (string) ( $state['blocked'] - time() ) ) );
	}
	$k = $state['keys'][ $auth ] ?? null;
	if ( ! $k || $k['revoked'] ) {
		$state['fails']   = array_values( array_filter( $state['fails'], function ( $t ) { return $t > time() - 600; } ) );
		$state['fails'][] = time();
		if ( count( $state['fails'] ) >= 10 ) {
			$state['blocked'] = time() + 1800;
			mk_error( 429, 'RATE_LIMITED', 'Забагато невдалих спроб з цієї адреси', array( 'retryAfterSeconds' => 1800 ), 'retry', array( 'retry-after' => '1800' ) );
		}
		mk_error( 403, 'SOURCE_NOT_ALLOWED', 'Доступ до API з цієї адреси заборонено' );
	}
	if ( null !== $role && $k['role'] !== $role ) {
		mk_error( 403, 'FORBIDDEN', 'Недостатньо прав' );
	}
	$state['keys'][ $auth ]['used'] = true;
	$me                             = $k;
	return $k;
}
function mk_need_mfa() {
	global $mfa, $state;
	$t = $state['mfa_token'];
	if ( ! $t || $mfa !== $t['token'] || $t['expires'] < time() ) {
		mk_error( 403, 'FORBIDDEN', 'Потрібне підтвердження MFA: POST /v1/auth/mfa/verify і заголовок x-mfa-token' );
	}
}
const MK_SITE_ACTIONS = array( 'disconnect_site', 'change_site' );
// verifyKepConfirmation. Параметры действия должны совпасть с подписанными.
function mk_kep( $action, $params ) {
	global $body, $state;
	$kep = $body['kep'] ?? null;
	if ( null === $kep ) {
		if ( in_array( $action, MK_SITE_ACTIONS, true ) || $state['pinned'] ) {
			mk_error( 403, 'KEP_CONFIRMATION_REQUIRED', 'Дія потребує підтвердження КЕП' );
		}
		return;
	}
	if ( ! is_array( $kep ) || array_diff( array_keys( $kep ), array( 'challengeId', 'signature' ) ) || empty( $kep['challengeId'] ) ) {
		mk_error( 422, 'VALIDATION_ERROR', 'kep: { challengeId }' );
	}
	$ch = $state['challenges'][ $kep['challengeId'] ] ?? null;
	if ( ! $ch ) {
		mk_error( 404, 'KEP_CHALLENGE_NOT_FOUND', 'Виклик не знайдено' );
	}
	if ( $ch['used'] ) {
		mk_error( 409, 'KEP_CHALLENGE_USED', 'Виклик уже використано' );
	}
	if ( $ch['expires'] < time() ) {
		mk_error( 409, 'KEP_CHALLENGE_EXPIRED', 'Виклик прострочено' );
	}
	if ( ! $ch['confirmed'] ) {
		mk_error( 409, 'KEP_CHALLENGE_NOT_SIGNED', 'Виклик ще не підписано' );
	}
	ksort( $params );
	$signed = $ch['params'];
	ksort( $signed );
	if ( $ch['action'] !== $action || json_encode( $signed ) !== json_encode( $params ) ) {
		mk_error( 409, 'KEP_CHALLENGE_MISMATCH', 'Поля дії не збігаються з викликом', array( 'signed' => $signed, 'got' => $params ) );
	}
	$state['challenges'][ $kep['challengeId'] ]['used'] = true;
}
function mk_live_keys( $role ) {
	global $state;
	$out = array();
	foreach ( $state['keys'] as $v ) {
		if ( $v['role'] === $role && ! $v['revoked'] ) {
			$out[] = $v;
		}
	}
	return $out;
}

// ── Управление моком ─────────────────────────────────────────────────────
// Как Kasa: тип application/x-www-form-urlencoded принимается только формами /connect/*,
// остальным маршрутам — 415. cURL WordPress ставит его на любой POST без тела.
$ctype = isset( $_SERVER['CONTENT_TYPE'] ) ? strtolower( (string) $_SERVER['CONTENT_TYPE'] ) : '';
if ( 0 === strpos( $ctype, 'application/x-www-form-urlencoded' ) && 0 !== strpos( (string) $path, '/connect/' ) && 0 !== strpos( (string) $path, '/mock/' ) ) {
	mk_log( '415' );
	mk_error( 415, 'UNSUPPORTED_MEDIA_TYPE', 'Unsupported Media Type', null, 'fix' );
}
if ( 'POST' === $method && '/mock/pin' === $path ) {
	$state['pinned'] = ! empty( $body['pinned'] );
	mk_json( 200, array( 'pinned' => $state['pinned'] ) );
}
if ( 'POST' === $method && '/mock/offer' === $path ) {
	$state['offer'] = array( 'required' => ! empty( $body['required'] ), 'restricted' => ! empty( $body['restricted'] ) );
	mk_json( 200, $state['offer'] );
}
if ( 'POST' === $method && '/mock/revoke-admin' === $path ) {
	mk_revoke_role( array( 'tenant_admin' ) );
	mk_json( 200, array( 'revoked' => true ) );
}
if ( 'POST' === $method && '/mock/site' === $path ) {
	$state['tenant']['site'] = mk_site( $body['site'] ?? '' );
	mk_json( 200, array( 'site' => $state['tenant']['site'] ) );
}
if ( 'GET' === $method && '/mock/log' === $path ) {
	$log = $state['log'];
	mk_save();
	header( 'content-type: text/plain' );
	echo implode( "\n", $log ) . "\n";
	exit;
}
if ( 'GET' === $method && '/mock/state' === $path ) {
	mk_save();
	header( 'content-type: application/json' );
	echo json_encode( array( 'invoice_posts' => $state['billing']['posts'] ?? 0, 'invoices' => count( $state['billing']['invoices'] ?? array() ), 'inv_qr_calls' => $state['inv_qr_calls'] ?? 0, 'nbu_calls' => $state['nbu_calls'] ?? 0, 'ledger_calls' => $state['ledger_calls'] ?? 0, 'qr_calls' => $state['qr_calls'] ?? 0, 'creds' => array_values( $state['creds'] ?? array() ), 'regs' => array_keys( $state['regs'] ?? array() ), 'forms' => array_values( array_map( function ( $f ) { return $f['kind'] . ':' . $f['status']; }, $state['forms'] ?? array() ) ), 'auditors' => count( array_filter( $state['keys'], function ( $k ) { return 'auditor' === $k['role'] && ! $k['revoked']; } ) ), 'taxgroup_puts' => $state['taxgroup_puts'] ?? 0, 'katottg_calls' => $state['katottg_calls'] ?? 0, 'docs' => count( $state['docs'] ), 'commands' => count( $state['commands'] ), 'public_links' => $state['public_links'] ?? 0, 'blocked' => $state['blocked'], 'fails' => count( $state['fails'] ), 'pinned' => $state['pinned'], 'offer' => $state['offer'], 'site' => $state['tenant']['site'] ?? null, 'webhooks' => array_values( $state['webhooks'] ), 'adminKeys' => count( mk_live_keys( 'tenant_admin' ) ), 'operatorKeys' => count( mk_live_keys( 'operator' ) ) ), JSON_UNESCAPED_SLASHES );
	exit;
}

// ── НБУ (стадия 9): формат — живой ответ bank.gov.ua (tests/unit/fixtures/nbu-eur-20261119.json) ──
// Флаг nbu_down — НБУ недоступен (503 страницей), неизвестная валюта — пустой массив.
if ( 'GET' === $method && '/NBUStatService/v1/statdirectory/exchange' === $path ) {
	$state['nbu_calls'] = ( $state['nbu_calls'] ?? 0 ) + 1;
	$state['log'][]     = 'NBU ' . ( $_GET['valcode'] ?? '' ) . ' ' . ( $_GET['date'] ?? '' );
	mk_save();
	if ( mk_flag( 'nbu_down' ) ) {
		http_response_code( 503 );
		header( 'content-type: text/html' );
		echo '<html><body>Service unavailable</body></html>';
		exit;
	}
	$rates = array(
		'EUR' => array( 978, 'Євро', '49.5717' ),
		'USD' => array( 840, 'Долар США', '41.6560' ),
	);
	$code  = strtoupper( (string) ( $_GET['valcode'] ?? '' ) );
	$date  = (string) ( $_GET['date'] ?? '' );
	header( 'content-type: application/json; charset=utf-8' );
	if ( ! isset( $rates[ $code ] ) || ! preg_match( '/^(\d{4})(\d{2})(\d{2})$/', $date, $d ) ) {
		echo "[\n]\n";
		exit;
	}
	$r = $rates[ $code ];
	echo "[\n{ \n\"r030\":" . $r[0] . ',"txt":"' . $r[1] . '","rate":' . $r[2] . ',"cc":"' . $code . '","exchangedate":"' . $d[3] . '.' . $d[2] . '.' . $d[1] . "\",\"special\":null\n }\n]\n";
	exit;
}

if ( 'GET' === $method && '/health/live' === $path ) {
	mk_json( 200, array( 'status' => 'ok' ) );
}

// ── /connect ─────────────────────────────────────────────────────────────
if ( 'GET' === $method && '/connect' === $path ) {
	$q    = $_GET;
	$site = mk_site( $q['site_url'] ?? '' );
	$ok   = ( $q['client'] ?? '' ) === 'woocommerce'
		&& null !== $site
		&& mk_origin( $q['redirect_uri'] ?? '' ) === mk_origin( $site )
		&& false === strpos( $q['redirect_uri'] ?? '', '#' )
		&& preg_match( '/^[\x21-\x7e]{1,512}$/', $q['state'] ?? '' )
		&& ( $q['code_challenge_method'] ?? '' ) === 'S256'
		&& preg_match( '/^[A-Za-z0-9_-]{43}$/', $q['code_challenge'] ?? '' )
		&& in_array( $q['intent'] ?? 'connect', array( 'connect', 'offer' ), true );
	if ( ! $ok ) {
		mk_log( '400' );
		mk_save();
		http_response_code( 400 );
		echo 'Mock Kasa: invalid connect parameters';
		exit;
	}
	$sep = false === strpos( $q['redirect_uri'], '?' ) ? '?' : '&';
	if ( 'offer' === ( $q['intent'] ?? '' ) ) {
		if ( ! $state['tenant'] || mk_origin( $state['tenant']['site'] ) !== mk_origin( $site ) ) {
			mk_log( '404' );
			mk_save();
			http_response_code( 404 );
			echo 'Mock Kasa: organization not found';
			exit;
		}
		$state['offer'] = array( 'required' => false, 'restricted' => false );
		mk_log( '302 offer' );
		mk_save();
		header( 'Location: ' . $q['redirect_uri'] . $sep . http_build_query( array( 'offer' => 'accepted', 'state' => $q['state'] ) ), true, 302 );
		exit;
	}
	$code                    = bin2hex( random_bytes( 32 ) );
	$state['codes'][ $code ] = array( 'challenge' => $q['code_challenge'], 'redirect' => $q['redirect_uri'], 'site' => $site, 'used_at' => null, 'key' => null );
	mk_log( '302' );
	mk_save();
	header( 'Location: ' . $q['redirect_uri'] . $sep . http_build_query( array( 'code' => $code, 'state' => $q['state'] ) ), true, 302 );
	exit;
}

// ── /v1/connect/token ────────────────────────────────────────────────────
if ( 'POST' === $method && '/v1/connect/token' === $path ) {
	if ( array_diff( array_keys( $body ), array( 'code', 'codeVerifier', 'redirectUri' ) ) ) {
		mk_error( 422, 'VALIDATION_ERROR', 'strict body' );
	}
	$code = (string) ( $body['code'] ?? '' );
	$c    = $state['codes'][ $code ] ?? null;
	if ( ! $c || mk_b64url( hash( 'sha256', (string) ( $body['codeVerifier'] ?? '' ), true ) ) !== $c['challenge'] || ( $body['redirectUri'] ?? '' ) !== $c['redirect'] ) {
		mk_error( 400, 'CONNECT_CODE_INVALID', 'Код підключення недійсний', null, 'fix' );
	}
	if ( null !== $c['used_at'] ) {
		$prev = $state['keys'][ $c['key'] ] ?? null;
		// Повторный обмен в 60 с, если выданный ключ не использован.
		if ( time() - $c['used_at'] > 60 || ! $prev || $prev['used'] ) {
			mk_error( 400, 'CONNECT_CODE_INVALID', 'Код підключення вже використано', null, 'fix' );
		}
		$state['keys'][ $c['key'] ]['revoked'] = true;
		$key                                  = mk_new_key( 'tenant_admin', $state['tenant']['admin'], 'woocommerce' );
		$state['codes'][ $code ]['key']       = $key;
		mk_json( 200, array( 'tenantId' => $state['tenant']['id'], 'apiKey' => $key, 'created' => false, 'siteUrl' => $c['site'], 'ownerEmail' => 'owner@example.com', 'owner' => array( 'confirmed' => $state['pinned'] ) ) );
	}
	$created = null === $state['tenant'];
	if ( $created ) {
		$state['tenant'] = array( 'id' => mk_uuid(), 'admin' => mk_uuid(), 'site' => $c['site'] );
	} else {
		// reconnectSiteTx: ключи tenant_admin и operator отозваны, TOTP сброшен, адрес — из этого подключения.
		mk_revoke_role( array( 'tenant_admin', 'operator' ) );
		$state['tenant']['site'] = $c['site'];
		foreach ( $state['challenges'] as $id => $ch ) {
			$state['challenges'][ $id ]['used'] = true;
		}
	}
	$state['secret']                    = null;
	$state['last_step']                 = null;
	$key                                = mk_new_key( 'tenant_admin', $state['tenant']['admin'], 'woocommerce' );
	$state['codes'][ $code ]['used_at'] = time();
	$state['codes'][ $code ]['key']     = $key;
	mk_json( 200, array( 'tenantId' => $state['tenant']['id'], 'apiKey' => $key, 'created' => $created, 'siteUrl' => $c['site'], 'ownerEmail' => 'owner@example.com', 'owner' => array( 'confirmed' => $state['pinned'] ) ) );
}

// ── MFA ──────────────────────────────────────────────────────────────────
if ( 'POST' === $method && '/v1/auth/mfa/enroll' === $path ) {
	mk_auth( 'tenant_admin' );
	if ( $state['secret'] ) {
		mk_error( 409, 'MFA_ALREADY_ENROLLED', 'TOTP вже налаштовано' );
	}
	$alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
	$secret   = '';
	for ( $i = 0; $i < 32; $i++ ) {
		$secret .= $alphabet[ random_int( 0, 31 ) ];
	}
	$state['secret'] = $secret;
	mk_json( 201, array( 'secret' => $secret ) );
}
if ( 'POST' === $method && '/v1/auth/mfa/verify' === $path ) {
	mk_auth( 'tenant_admin' );
	$code = (string) ( $body['code'] ?? '' );
	$now  = (int) floor( time() / 30 );
	$hit  = null;
	foreach ( array( $now - 1, $now, $now + 1 ) as $s ) {
		if ( $state['secret'] && hash_equals( mk_totp( $state['secret'], $s ), $code ) ) {
			$hit = $s;
		}
	}
	if ( null === $hit ) {
		mk_error( 403, 'FORBIDDEN', 'Невірний код MFA' );
	}
	if ( null !== $state['last_step'] && $hit <= $state['last_step'] ) {
		mk_error( 409, 'MFA_CODE_REPLAY', 'Код уже використано' );
	}
	$state['last_step'] = $hit;
	$state['mfa_token'] = array( 'token' => 'mfa_' . bin2hex( random_bytes( 8 ) ), 'expires' => time() + 900 );
	mk_json( 200, array( 'mfaToken' => $state['mfa_token']['token'], 'expiresAt' => gmdate( 'c', $state['mfa_token']['expires'] ) ) );
}

// ── Организация, оферта ──────────────────────────────────────────────────
if ( 'GET' === $method && '/v1/tenant' === $path ) {
	mk_auth();
	mk_json( 200, array( 'tenantId' => $state['tenant']['id'], 'name' => 'ФОП Тестовий', 'apiAccess' => 'public', 'owner' => array( 'edrpou' => null, 'drfo' => $state['pinned'] ? '1234567890' : null, 'pinnedAt' => $state['pinned'] ? gmdate( 'c' ) : null ), 'kep' => array( 'policy' => $state['pinned'] ? 'required' : 'optional' ), 'taxOffice' => null, 'cabinet' => $state['cabinet'] ?? null ) );
}
// Биллинг. Состояние — $state['billing'] (mk_billing()).
// /mock/billing { balance, period, threshold } задаёт состояние; /mock/pay { amount } зачисляет оплату (счёт → paid).
// Флаги: issuer_unconfirmed (409 BILLING_ISSUER_UNCONFIRMED на POST /v1/billing/invoices).
// POST /v1/billing/invoices без идемпотентности: каждый POST — новый счёт (как в Kasa).
function mk_billing() {
	global $state;
	if ( ! isset( $state['billing'] ) ) {
		$state['billing'] = array( 'balance' => 0, 'period' => null, 'threshold' => 5000, 'ledger' => array(), 'seq' => 0, 'invoices' => array(), 'periods' => array(), 'posts' => 0 );
	}
	return $state['billing'];
}
function mk_money( $kop ) {
	return ( $kop < 0 ? '-' : '' ) . intdiv( abs( $kop ), 100 ) . '.' . str_pad( (string) ( abs( $kop ) % 100 ), 2, '0', STR_PAD_LEFT );
}
function mk_ledger_add( $type, $kop, $extra = array() ) {
	global $state;
	mk_billing();
	$state['billing']['seq']++;
	$state['billing']['balance'] += $kop;
	$state['billing']['ledger'][] = $extra + array( 'seq' => (string) $state['billing']['seq'], 'type' => $type, 'amount' => mk_money( $kop ), 'balanceAfter' => mk_money( $state['billing']['balance'] ), 'periodId' => $state['billing']['period']['id'] ?? null, 'operationId' => null, 'operationType' => null, 'ordinal' => null, 'paymentRef' => null, 'invoiceId' => null, 'note' => null, 'createdAt' => gmdate( 'c' ), 'hash' => md5( (string) $state['billing']['seq'] ) );
}
function mk_tiers() {
	return array( array( 'from' => 1, 'upTo' => 100, 'unitPrice' => '1.00', 'blockPrice' => null ), array( 'from' => 101, 'upTo' => 200, 'unitPrice' => '0.50', 'blockPrice' => null ), array( 'from' => 201, 'upTo' => 3000, 'unitPrice' => null, 'blockPrice' => '50.00' ), array( 'from' => 3001, 'upTo' => null, 'unitPrice' => '0.10', 'blockPrice' => null ) );
}
function mk_billing_view() {
	global $state;
	$b   = mk_billing();
	$o   = $state['offer'];
	$p   = $b['period'];
	$ops = $p ? $p['operations'] : 0;
	$next = $ops < 100 ? 100 : ( $ops < 200 ? 50 : ( 200 === $ops ? 5000 : ( $ops < 3000 ? 0 : 10 ) ) );
	return array(
		'clientType' => 'end_client', 'billingMode' => 'prepaid', 'blocking' => true, 'source' => 'woocommerce', 'terms' => 'offer', 'provider' => null, 'legalEntity' => null,
		'plan' => array( 'code' => 'end-client-2026-09b', 'name' => 'Кінцевий клієнт', 'periodDays' => 30, 'pricesIncludeVat' => false, 'charges' => true, 'tiers' => mk_tiers() ),
		'balance' => mk_money( $b['balance'] ), 'currency' => 'UAH',
		'period' => $p ? array( 'id' => $p['id'], 'startsAt' => $p['startsAt'], 'endsAt' => $p['endsAt'], 'openedBy' => $p['openedBy'], 'operations' => $p['operations'], 'charged' => mk_money( $p['charged'] ) ) : null,
		'nextOperationPrice' => mk_money( $next ),
		'lowBalance' => array( 'threshold' => mk_money( $b['threshold'] ), 'below' => $b['threshold'] > 0 && $b['balance'] < $b['threshold'], 'notifiedAt' => null ),
		'offer' => array( 'version' => '2026-10-01', 'acceptedAt' => '2026-10-02T10:00:00Z', 'method' => 'email_code', 'context' => 'signup', 'currentVersion' => $o['required'] ? '2026-12-01' : '2026-10-01', 'currentUrl' => 'https://kasa.masterkit.ua/offer', 'currentEffectiveAt' => '2026-12-01T00:00:00Z', 'acceptBy' => '2026-12-15T00:00:00Z', 'acceptRequired' => $o['required'], 'restricted' => $o['required'] && $o['restricted'] ),
	);
}
function mk_open_period( $by ) {
	global $state;
	mk_billing();
	if ( ! $state['billing']['period'] ) {
		$state['billing']['period'] = array( 'id' => 'per-' . bin2hex( random_bytes( 4 ) ), 'startsAt' => gmdate( 'c' ), 'endsAt' => gmdate( 'c', time() + 30 * 86400 ), 'openedBy' => $by, 'operations' => 0, 'charged' => 0 );
	}
}
function mk_invoice_text( $inv ) {
	return "РАХУНОК НА ОПЛАТУ № {$inv['number']} від " . substr( $inv['issuedAt'], 0, 10 ) . "\nПостачальник: ТОВ «Мастеркіт» (тест)\nЄДРПОУ: 00000000\nIBAN: UA00 0000 0000 0000 0000 0000 0000 0\nПлатник: ФОП Тестовий\nПередплата послуг програмного РРО MasterKit Kasa\nРазом до сплати: {$inv['amount']} грн, без ПДВ\nСплатити до: " . substr( $inv['dueAt'], 0, 10 ) . "\nПризначення платежу: {$inv['purpose']}\n";
}
if ( 'GET' === $method && '/v1/billing' === $path ) {
	mk_auth();
	mk_json( 200, mk_billing_view() );
}
if ( 'PATCH' === $method && '/v1/billing/settings' === $path ) {
	mk_auth( 'tenant_admin' );
	$t = (string) ( $body['lowBalanceThreshold'] ?? '' );
	if ( ! preg_match( '/^\d{1,13}(\.\d{1,2})?$/', $t ) || (float) $t > 100000 ) {
		mk_error( 422, 'VALIDATION_ERROR', 'Поріг низького балансу — не більше 100000.00' );
	}
	mk_billing();
	$state['billing']['threshold'] = (int) round( (float) $t * 100 );
	mk_json( 200, mk_billing_view() );
}
if ( 'GET' === $method && '/v1/billing/ledger' === $path ) {
	mk_auth();
	if ( array_diff( array_keys( $_GET ), array( 'limit', 'cursor' ) ) || ( isset( $_GET['cursor'] ) && ! ctype_digit( (string) $_GET['cursor'] ) ) ) {
		mk_error( 422, 'VALIDATION_ERROR', 'ledger query: { limit, cursor } strict' );
	}
	$limit = max( 1, min( 500, (int) ( $_GET['limit'] ?? 100 ) ) );
	$cur   = isset( $_GET['cursor'] ) ? (int) $_GET['cursor'] : 0;
	$rows  = array_values( array_filter( mk_billing()['ledger'], function ( $e ) use ( $cur ) { return (int) $e['seq'] > $cur; } ) );
	$rows  = array_slice( $rows, 0, $limit );
	$state['ledger_calls'] = ( $state['ledger_calls'] ?? 0 ) + 1;
	mk_json( 200, array( 'entries' => $rows, 'nextCursor' => count( $rows ) === $limit ? $rows[ $limit - 1 ]['seq'] : null ) );
}
if ( 'GET' === $method && '/v1/billing/periods' === $path ) {
	mk_auth();
	$b   = mk_billing();
	$out = $b['periods'];
	if ( $b['period'] ) {
		array_unshift( $out, array( 'id' => $b['period']['id'], 'planCode' => 'end-client-2026-09b', 'charging' => true, 'startsAt' => $b['period']['startsAt'], 'endsAt' => $b['period']['endsAt'], 'openedBy' => $b['period']['openedBy'], 'operations' => $b['period']['operations'], 'charged' => mk_money( $b['period']['charged'] ), 'status' => 'open', 'closedAt' => null ) );
	}
	mk_json( 200, array( 'periods' => $out ) );
}
if ( 'POST' === $method && '/v1/billing/invoices' === $path ) {
	mk_auth( 'tenant_admin' );
	mk_billing();
	$state['billing']['posts']++;
	$amount = (string) ( $body['amount'] ?? '' );
	if ( ! preg_match( '/^\d{1,13}(\.\d{1,2})?$/', $amount ) || (float) $amount <= 0 ) {
		mk_error( 422, 'VALIDATION_ERROR', 'Сума рахунку має бути більшою за нуль' );
	}
	if ( $state['offer']['required'] && $state['offer']['restricted'] ) {
		mk_error( 409, 'OFFER_ACCEPT_REQUIRED', 'Прийміть нову версію оферти', array( 'connect' => '/connect?intent=offer' ) );
	}
	if ( mk_flag( 'issuer_unconfirmed' ) ) {
		mk_error( 409, 'BILLING_ISSUER_UNCONFIRMED', 'Адресу отримувача платежів не підтверджено; рахунок не виставляється' );
	}
	$n   = count( $state['billing']['invoices'] ) + 1;
	$id  = sprintf( '%08x-0000-4000-8000-%012x', $n, $n );
	$num = sprintf( 'MK-%s-%06d', gmdate( 'Y' ), $n );
	$amt = mk_money( (int) round( (float) $amount * 100 ) );
	$inv = array( 'invoiceId' => $id, 'number' => $num, 'kind' => 'prepayment', 'status' => 'issued', 'amount' => $amt, 'vat' => '0.00', 'currency' => 'UAH', 'description' => 'Передплата послуг програмного РРО MasterKit Kasa', 'purpose' => "Оплата за рахунком № $num від " . gmdate( 'd.m.Y' ) . ', без ПДВ', 'periodId' => null, 'issuer' => array( 'name' => 'ТОВ «Мастеркіт» (тест)' ), 'payer' => array( 'fullName' => 'ФОП Тестовий', 'edrpou' => null ), 'issuedAt' => gmdate( 'c' ), 'dueAt' => gmdate( 'c', time() + 5 * 86400 ), 'paidAt' => null );
	$state['billing']['invoices'][ $id ] = $inv;
	mk_json( 201, $inv + array( 'text' => mk_invoice_text( $inv ) ) );
}
if ( 'GET' === $method && '/v1/billing/invoices' === $path ) {
	mk_auth();
	$list = array_reverse( array_values( mk_billing()['invoices'] ) );
	mk_json( 200, array( 'invoices' => array_slice( $list, 0, 100 ) ) );
}
if ( 'GET' === $method && preg_match( '#^/v1/billing/invoices/([0-9a-f-]{36})(/text|/qr\.svg)?$#', $path, $m ) ) {
	mk_auth();
	$inv = mk_billing()['invoices'][ $m[1] ] ?? null;
	if ( ! $inv ) {
		mk_error( 404, 'NOT_FOUND', 'Рахунок не знайдено' );
	}
	if ( '/text' === ( $m[2] ?? '' ) ) {
		http_response_code( 200 );
		header( 'content-type: text/plain; charset=utf-8' );
		echo mk_invoice_text( $inv );
		mk_save();
		exit;
	}
	if ( '/qr.svg' === ( $m[2] ?? '' ) ) {
		$state['inv_qr_calls'] = ( $state['inv_qr_calls'] ?? 0 ) + 1;
		http_response_code( 200 );
		header( 'content-type: image/svg+xml; charset=utf-8' );
		echo '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 29 29" width="200" height="200"><rect width="29" height="29" fill="#fff"/><path d="M1 1h7v7H1zM21 1h7v7h-7zM1 21h7v7H1zM10 10h9v9h-9z" fill="#000"/><text x="14.5" y="16.5" font-size="5" text-anchor="middle" fill="#fff">₴</text></svg>';
		mk_save();
		exit;
	}
	mk_json( 200, $inv );
}
if ( 'POST' === $method && '/mock/billing' === $path ) {
	mk_billing();
	if ( isset( $body['balance'] ) ) {
		$state['billing']['balance'] = (int) round( (float) $body['balance'] * 100 );
	}
	if ( isset( $body['threshold'] ) ) {
		$state['billing']['threshold'] = (int) round( (float) $body['threshold'] * 100 );
	}
	if ( ! empty( $body['period'] ) ) {
		mk_open_period( 'usage' );
	}
	if ( ! empty( $body['closed_period'] ) ) {
		$state['billing']['periods'][] = array( 'id' => 'per-old', 'planCode' => 'end-client-2026-09b', 'charging' => true, 'startsAt' => gmdate( 'c', time() - 60 * 86400 ), 'endsAt' => gmdate( 'c', time() - 30 * 86400 ), 'openedBy' => 'payment', 'operations' => 42, 'charged' => '42.00', 'status' => 'closed', 'closedAt' => gmdate( 'c', time() - 30 * 86400 ) );
	}
	mk_json( 200, mk_billing_view() );
}
if ( 'POST' === $method && '/mock/pay' === $path ) {
	mk_billing();
	$kop = (int) round( (float) ( $body['amount'] ?? 0 ) * 100 );
	$inv = null;
	foreach ( $state['billing']['invoices'] as $id => $i ) {
		if ( 'issued' === $i['status'] ) {
			$inv = $id;
		}
	}
	if ( $inv ) {
		$state['billing']['invoices'][ $inv ]['status'] = 'paid';
		$state['billing']['invoices'][ $inv ]['paidAt'] = gmdate( 'c' );
	}
	mk_open_period( 'payment' );
	mk_ledger_add( 'payment', $kop, array( 'paymentRef' => 'PP-' . $state['billing']['seq'], 'invoiceId' => $inv ) );
	$state['flags']['funds'] = false;
	mk_json( 200, mk_billing_view() );
}

// ── Подтверждение на странице Kasa ───────────────────────────────────────
if ( 'POST' === $method && '/v1/kep/challenges' === $path ) {
	mk_auth( 'tenant_admin' );
	$action = (string) ( $body['action'] ?? '' );
	$params = isset( $body['params'] ) && is_array( $body['params'] ) ? $body['params'] : array();
	$known  = array( 'disconnect_site', 'change_site', 'issue_api_key', 'revoke_api_key', 'issue_registrar_key', 'connect_credential', 'rotate_credential', 'create_principal', 'revoke_principal' );
	if ( ! in_array( $action, $known, true ) ) {
		mk_error( 422, 'VALIDATION_ERROR', 'action' );
	}
	if ( 'disconnect_site' === $action && $params ) {
		mk_error( 422, 'VALIDATION_ERROR', 'disconnect_site: params {} strict' );
	}
	if ( 'change_site' === $action ) {
		$n = mk_site( $params['siteUrl'] ?? '' );
		if ( null === $n || array_diff( array_keys( $params ), array( 'siteUrl' ) ) ) {
			mk_error( 422, 'VALIDATION_ERROR', 'change_site: { siteUrl }' );
		}
		$params['siteUrl'] = $n;
	}
	if ( 'revoke_api_key' === $action && ( strlen( (string) ( $params['reason'] ?? '' ) ) < 3 || empty( $params['keyId'] ) ) ) {
		mk_error( 422, 'VALIDATION_ERROR', 'revoke_api_key: { principalId, keyId, reason }' );
	}
	if ( in_array( $action, array( 'connect_credential', 'rotate_credential' ), true ) && ( empty( $params['credentialRef'] ) || ( 'connect_credential' === $action && isset( $state['creds'][ $params['credentialRef'] ] ) ) ) ) {
		// Занятое имя (и удалённые его держат): страница реквизитов упала бы без возврата на сайт.
		mk_error( 409, 'CREDENTIAL_EXISTS', 'credentialRef зайнято', array( 'credentialRef' => $params['credentialRef'] ?? null ) );
	}
	if ( ! $state['pinned'] && ! in_array( $action, MK_SITE_ACTIONS, true ) && 'connect_credential' !== $action ) {
		mk_error( 409, 'KEP_OWNER_NOT_PINNED', 'За організацією ще не закріплено платника' );
	}
	$id                         = mk_uuid();
	$state['challenges'][ $id ] = array( 'action' => $action, 'params' => $params, 'confirmed' => false, 'used' => false, 'expires' => time() + 900 );
	$statement                  = 'disconnect_site' === $action ? 'Підтверджую відключення сайту від організації.' : 'Mock: ' . $action;
	mk_json( 201, array( 'challengeId' => $id, 'action' => $action, 'statement' => $statement, 'payload' => base64_encode( $statement ), 'payloadSha256' => hash( 'sha256', $statement ), 'expiresAt' => gmdate( 'c', time() + 900 ) ) );
}
if ( 'GET' === $method && '/connect/confirm' === $path ) {
	$q  = $_GET;
	$ch = $state['challenges'][ $q['challenge'] ?? '' ] ?? null;
	$ok = $ch && ! $ch['used'] && ! $ch['confirmed'] && $ch['expires'] > time()
		&& preg_match( '/^[\x21-\x7e]{1,512}$/', $q['state'] ?? '' )
		&& mk_origin( $q['redirect_uri'] ?? '' ) === mk_origin( $state['tenant']['site'] ?? '' );
	if ( ! $ok ) {
		// Kasa показывает страницу ошибки без переадресации: плагин об этом не узнаёт.
		mk_log( '400' );
		mk_save();
		http_response_code( 400 );
		echo 'Mock Kasa: confirmation is not possible';
		exit;
	}
	$state['challenges'][ $q['challenge'] ]['confirmed'] = true;
	if ( in_array( $ch['action'], array( 'connect_credential', 'rotate_credential' ), true ) ) {
		// Страница сама выполняет действие (enroll/rotate через signer-gateway); первый ключ закрепляет владельца.
		$ref = (string) $ch['params']['credentialRef'];
		if ( 'connect_credential' === $ch['action'] ) {
			$fp = mk_flag( 'twin' ) && $state['creds'] ? reset( $state['creds'] )['fp'] : bin2hex( random_bytes( 10 ) );
			$state['creds'][ $ref ] = array( 'ref' => $ref, 'status' => 'active', 'kind' => mk_flag( 'seal' ) ? 'seal' : 'personal', 'fp' => $fp, 'name' => mk_flag( 'seal' ) ? 'ТОВ "ТРЕЙДМІНІСТР"' : 'Тестенко Олена Петрівна', 'registry' => 'unknown', 'created' => gmdate( 'c' ) );
			$state['pinned'] = true;
		} elseif ( isset( $state['creds'][ $ref ] ) ) {
			$state['creds'][ $ref ]['status'] = 'active';
		}
		$state['challenges'][ $q['challenge'] ]['used'] = true;
		$sep = false === strpos( $q['redirect_uri'], '?' ) ? '?' : '&';
		mk_log( '302 ' . $ch['action'] );
		mk_save();
		header( 'Location: ' . $q['redirect_uri'] . $sep . http_build_query( array( 'challenge' => $q['challenge'], 'kep' => 'signed', 'credential' => 'connect_credential' === $ch['action'] ? 'connected' : 'rotated', 'state' => $q['state'] ) ), true, 302 );
		exit;
	}
	$by_email = in_array( $ch['action'], MK_SITE_ACTIONS, true ) && ! $state['pinned'];
	$sep      = false === strpos( $q['redirect_uri'], '?' ) ? '?' : '&';
	mk_log( '302 ' . ( $by_email ? 'confirmed' : 'signed' ) );
	mk_save();
	header( 'Location: ' . $q['redirect_uri'] . $sep . http_build_query( array( 'challenge' => $q['challenge'], 'kep' => $by_email ? 'confirmed' : 'signed', 'state' => $q['state'] ) ), true, 302 );
	exit;
}

// ── Доступ сайта ─────────────────────────────────────────────────────────
if ( 'POST' === $method && '/v1/connect/disconnect' === $path ) {
	mk_auth( 'tenant_admin' );
	mk_need_mfa();
	if ( array_diff( array_keys( $body ), array( 'kep' ) ) ) {
		mk_error( 422, 'VALIDATION_ERROR', 'strict { kep }' );
	}
	mk_kep( 'disconnect_site', array() );
	$n = count( mk_live_keys( 'tenant_admin' ) ) + count( mk_live_keys( 'operator' ) );
	mk_revoke_role( array( 'tenant_admin', 'operator' ) );
	mk_json( 200, array( 'disconnected' => true, 'siteUrl' => $state['tenant']['site'], 'revokedKeys' => $n, 'closingShifts' => array(), 'kepChallengeId' => $body['kep']['challengeId'] ) );
}
if ( 'PATCH' === $method && '/v1/connect/site' === $path ) {
	mk_auth( 'tenant_admin' );
	mk_need_mfa();
	if ( array_diff( array_keys( $body ), array( 'siteUrl', 'kep' ) ) ) {
		mk_error( 422, 'VALIDATION_ERROR', 'strict { siteUrl, kep }' );
	}
	$n = mk_site( $body['siteUrl'] ?? '' );
	if ( null === $n ) {
		mk_error( 422, 'VALIDATION_ERROR', 'адреса сайту: https (http — лише для localhost), без логіна, пароля й #' );
	}
	if ( $n === $state['tenant']['site'] ) {
		mk_json( 200, array( 'siteUrl' => $n, 'changed' => false ) );
	}
	mk_kep( 'change_site', array( 'siteUrl' => $n ) );
	$prev                    = $state['tenant']['site'];
	$state['tenant']['site'] = $n;
	mk_json( 200, array( 'siteUrl' => $n, 'previousSiteUrl' => $prev, 'changed' => true, 'kepChallengeId' => $body['kep']['challengeId'] ) );
}

// ── Субъекты и ключи администратора ──────────────────────────────────────
if ( 'GET' === $method && '/v1/principals' === $path ) {
	mk_auth( 'tenant_admin' );
	$keys = array();
	foreach ( $state['keys'] as $v ) {
		if ( 'tenant_admin' === $v['role'] ) {
			$keys[] = array( 'keyId' => $v['keyId'], 'label' => $v['label'], 'createdAt' => $v['created'], 'expiresAt' => $v['expires'], 'revokedAt' => $v['revoked'] ? gmdate( 'c' ) : null, 'lastUsedAt' => null );
		}
	}
	mk_json( 200, array( 'principals' => array( array( 'principalId' => $state['tenant']['admin'], 'role' => 'tenant_admin', 'name' => 'Сайт', 'keys' => $keys ) ) ) );
}
if ( 'POST' === $method && preg_match( '#^/v1/principals/([0-9a-f-]{36})/keys$#', $path, $m ) && ! isset( $state['principals'][ $m[1] ] ) ) {
	mk_auth( 'tenant_admin' );
	mk_need_mfa();
	$label = (string) ( $body['label'] ?? '' );
	if ( '' === $label || strlen( $label ) > 64 ) {
		mk_error( 422, 'VALIDATION_ERROR', 'label' );
	}
	if ( $m[1] !== $state['tenant']['admin'] ) {
		mk_error( 404, 'NOT_FOUND', 'Субʼєкт не знайдено' );
	}
	if ( count( mk_live_keys( 'tenant_admin' ) ) >= 3 ) {
		mk_error( 409, 'TOO_MANY_KEYS', 'Не більше 3 діючих ключів' );
	}
	mk_kep( 'issue_api_key', array( 'principalId' => $m[1], 'label' => $label ) );
	$key = mk_new_key( 'tenant_admin', $m[1], $label );
	mk_json( 201, array( 'principalId' => $m[1], 'keyId' => $state['keys'][ $key ]['keyId'], 'apiKey' => $key, 'label' => $label, 'expiresAt' => $state['keys'][ $key ]['expires'] ) );
}
if ( 'DELETE' === $method && preg_match( '#^/v1/principals/([0-9a-f-]{36})/keys/([0-9a-f]+)$#', $path, $m ) ) {
	mk_auth( 'tenant_admin' );
	mk_need_mfa();
	$reason = (string) ( $body['reason'] ?? '' );
	if ( strlen( $reason ) < 3 || strlen( $reason ) > 200 ) {
		mk_error( 422, 'VALIDATION_ERROR', 'reason 3–200 (тіло DELETE не дійшло?)' );
	}
	mk_kep( 'revoke_api_key', array( 'principalId' => $m[1], 'keyId' => $m[2], 'reason' => $reason ) );
	foreach ( $state['keys'] as $k => $v ) {
		if ( $v['keyId'] === $m[2] && ! $v['revoked'] ) {
			$state['keys'][ $k ]['revoked'] = true;
			mk_json( 200, array( 'principalId' => $m[1], 'keyId' => $m[2], 'revoked' => true ) );
		}
	}
	mk_error( 404, 'NOT_FOUND', 'Діючий ключ не знайдено' );
}

// ── Вебхуки ──────────────────────────────────────────────────────────────
if ( 'GET' === $method && '/v1/webhooks' === $path ) {
	mk_auth( 'tenant_admin' );
	mk_json( 200, array( 'webhooks' => array_values( $state['webhooks'] ) ) );
}
if ( 'POST' === $method && '/v1/webhooks' === $path ) {
	mk_auth( 'tenant_admin' );
	$u = parse_url( (string) ( $body['url'] ?? '' ) );
	if ( ! $u || 'https' !== ( $u['scheme'] ?? '' ) || isset( $u['user'] ) ) {
		mk_error( 422, 'VALIDATION_ERROR', 'webhook url must be https' );
	}
	if ( empty( $body['events'] ) || ! is_array( $body['events'] ) ) {
		mk_error( 422, 'VALIDATION_ERROR', 'events' );
	}
	$id                       = mk_uuid();
	$state['webhooks'][ $id ] = array( 'id' => $id, 'url' => $body['url'], 'events' => $body['events'], 'active' => true, 'created_at' => gmdate( 'c' ) );
	mk_json( 201, array( 'id' => $id, 'url' => $body['url'], 'events' => $body['events'], 'secret' => 'whsec_' . bin2hex( random_bytes( 24 ) ) ) );
}
if ( 'DELETE' === $method && preg_match( '#^/v1/webhooks/([0-9a-f-]{36})$#', $path, $m ) ) {
	mk_auth( 'tenant_admin' );
	if ( ! isset( $state['webhooks'][ $m[1] ] ) ) {
		mk_error( 404, 'NOT_FOUND', 'Вебхук не знайдено' );
	}
	$state['webhooks'][ $m[1] ]['active'] = false;
	mk_json( 200, array( 'id' => $m[1], 'active' => false, 'pendingDropped' => 0 ) );
}

// ── Стадия 6: ключи DepositSign, кабинет ДПС, заявления, фискальные кассы, смены, учёт, КАТОТТГ ──
// Флаги (/mock/flags): cabinet_denied (409 CABINET_ACCESS_DENIED), not_registered (реестр ДПС не знает ключ,
// пока не зарегистрировано повідомлення), reject (ДПС отклоняет заявление), seal_denied (signWith →
// 409 KEP_SERVER_SIGN_FAILED: печатку не пускает kep_allowed_signers), twin (новый ключ — тот же сертификат).
function mk_cred_view( $c ) {
	global $state;
	$regs = array();
	foreach ( $state['regs'] as $r ) {
		if ( $r['credentialRef'] === $c['ref'] ) {
			$regs[] = array( 'registrarId' => $r['id'], 'fiscalNumber' => $r['fn'], 'status' => 'ready' );
		}
	}
	return array( 'credentialRef' => $c['ref'], 'provider' => 'depositsign', 'status' => $c['status'], 'keyKind' => $c['kind'], 'certificate' => array( 'fingerprint' => $c['fp'], 'subject' => array( 'fullName' => $c['name'], 'drfo' => 'seal' === $c['kind'] ? null : '1234567890', 'edrpou' => '45384395' ), 'notAfter' => gmdate( 'c', time() + 200 * 86400 ) ), 'registrars' => $regs, 'createdAt' => $c['created'] );
}
function mk_sign_with() {
	global $body, $state;
	if ( ! $state['pinned'] ) {
		mk_error( 409, 'KEP_OWNER_NOT_PINNED', 'За організацією ще не закріплено платника: спочатку підключіть реквізити підпису' );
	}
	$ref = (string) ( $body['signWith'] ?? '' );
	if ( ! isset( $state['creds'][ $ref ] ) || 'active' !== $state['creds'][ $ref ]['status'] ) {
		mk_error( 422, 'VALIDATION_ERROR', 'signWith: активні реквізити' );
	}
	if ( mk_flag( 'seal_denied' ) && 'seal' === $state['creds'][ $ref ]['kind'] ) {
		mk_error( 409, 'KEP_SERVER_SIGN_FAILED', 'Підпис виклику реквізитами «' . $ref . '» не вдався: Підписант не входить до списку дозволених для підтвердження дій', array( 'code' => 'KEP_SIGNER_NOT_ALLOWED' ) );
	}
}
function mk_form_new( $kind, $data ) {
	global $state;
	$id                    = mk_uuid();
	$state['forms'][ $id ] = $data + array( 'id' => $id, 'kind' => $kind, 'status' => 'confirmed', 'polls' => 0, 'receipt' => null, 'fiscalNumber' => null );
	return $id;
}
const MK_FORM_KINDS = array( 'trade-points' => 'point', 'trade-point-requests' => 'point_close', 'registrations' => 'registration', 'signer-registrations' => 'signer', 'kep-notices' => 'notice' );
function mk_point_view( $p ) {
	global $state;
	$regs = array();
	foreach ( $state['forms'] as $f ) {
		if ( 'registration' === $f['kind'] && ( $f['tradePointId'] ?? '' ) === $p['id'] ) {
			$regs[] = array( 'id' => $f['id'], 'action' => $f['action'] ?? 'register', 'status' => $f['status'], 'fiscalNumber' => $f['fiscalNumber'], 'name' => $f['name'] ?? null );
		}
	}
	$dps = array();
	foreach ( $p['dps'] as $d ) {
		$live  = $state['regs'][ $d['fiscalNumber'] ] ?? null;
		$dps[] = $d + array( 'connected' => $live ? array( 'registrarId' => $live['id'], 'status' => 'ready' ) : null );
	}
	return array( 'id' => $p['id'], 'name' => $p['name'], 'status' => $state['forms'][ $p['id'] ]['status'] ?? $p['status'], 'source' => $p['source'], 'taxObjectId' => null, 'address' => $p['address'], 'receipt' => $state['forms'][ $p['id'] ]['receipt'] ?? null, 'dpsRegistrars' => $dps, 'registrations' => $regs );
}
function mk_form_registered( &$f ) {
	global $state;
	if ( 'registration' === $f['kind'] ) {
		$point = &$state['points'][ $f['tradePointId'] ];
		if ( 'cancel' === ( $f['action'] ?? 'register' ) ) {
			foreach ( $point['dps'] as $i => $d ) {
				if ( $d['fiscalNumber'] === $f['fiscalNumber'] ) {
					$point['dps'][ $i ]['closed'] = true;
				}
			}
			return;
		}
		$n                 = count( $point['dps'] ) + 1;
		$f['fiscalNumber'] = '40000' . str_pad( (string) ( count( $state['forms'] ) * 7 + $n ), 5, '0', STR_PAD_LEFT );
		$point['dps'][]    = array( 'fiscalNumber' => $f['fiscalNumber'], 'localNumber' => (string) $n, 'name' => $f['name'] ?? 'MasterKasa', 'closed' => false );
	}
	if ( 'notice' === $f['kind'] && isset( $state['creds'][ $f['signWith'] ] ) ) {
		$state['creds'][ $f['signWith'] ]['registry'] = 'registered';
	}
}
if ( 'POST' === $method && in_array( $path, array( '/v1/credentials', '/v1/credentials/depositsign' ), true ) || ( 'POST' === $method && preg_match( '#^/v1/credentials/[\w-]+/rotate$#', $path ) ) ) {
	mk_auth( 'tenant_admin' );
	mk_error( 409, 'CREDENTIAL_PAGE_REQUIRED', 'Реквізити підпису організації сайту вводяться лише на сторінці Kasa (/connect/confirm)' );
}
if ( 'GET' === $method && '/v1/credentials' === $path ) {
	mk_auth();
	mk_json( 200, array( 'credentials' => array_values( array_map( 'mk_cred_view', $state['creds'] ) ) ) );
}
if ( 'POST' === $method && preg_match( '#^/v1/credentials/([\w-]+)/(freeze|unfreeze)$#', $path, $m ) ) {
	mk_auth( 'tenant_admin' );
	if ( 'unfreeze' === $m[2] ) {
		mk_need_mfa();
	}
	if ( ! isset( $state['creds'][ $m[1] ] ) ) {
		mk_error( 404, 'NOT_FOUND', 'Реквізити підпису не знайдено' );
	}
	$state['creds'][ $m[1] ]['status'] = 'freeze' === $m[2] ? 'frozen' : 'active';
	mk_json( 200, array( 'credentialRef' => $m[1], 'status' => $state['creds'][ $m[1] ]['status'] ) );
}
if ( 'DELETE' === $method && preg_match( '#^/v1/credentials/([\w-]+)$#', $path, $m ) ) {
	mk_auth( 'tenant_admin' );
	mk_need_mfa();
	if ( ! isset( $state['creds'][ $m[1] ] ) ) {
		mk_error( 404, 'NOT_FOUND', 'Реквізити підпису не знайдено' );
	}
	foreach ( $state['regs'] as $r ) {
		if ( $r['credentialRef'] === $m[1] && ! empty( $state['shifts'][ $r['fn'] ] ) && 'open' === $state['shifts'][ $r['fn'] ][0]['status'] ) {
			mk_error( 409, 'CREDENTIAL_IN_USE', 'Є каси з відкритою зміною або офлайн сесією', array( 'registrars' => array( $r['fn'] ) ) );
		}
	}
	$state['creds'][ $m[1] ]['status'] = 'deleted';
	mk_json( 200, array( 'credentialRef' => $m[1], 'status' => 'deleted' ) );
}
if ( 'POST' === $method && '/v1/dps/cabinet/sync' === $path ) {
	mk_auth( 'tenant_admin' );
	if ( mk_flag( 'cabinet_denied' ) ) {
		mk_error( 409, 'CABINET_ACCESS_DENIED', 'Електронний кабінет відхилив підпис', array( 'kind' => 'unauthorized' ), 'fix' );
	}
	$state['cabinet'] = array( 'syncedAt' => gmdate( 'c' ), 'identity' => array( 'fullName' => 'ТОВАРИСТВО З ОБМЕЖЕНОЮ ВІДПОВІДАЛЬНІСТЮ "ТРЕЙДМІНІСТР"', 'shortName' => 'ТОВ "ТРЕЙДМІНІСТР"', 'tin' => '45384395' ), 'taxOffice' => array( 'code' => 2657, 'name' => 'ГУ ДПС у м. Києві' ), 'objects' => max( 2, count( $state['points'] ) ), 'prro' => 1 );
	mk_json( 200, array( 'status' => 'succeeded', 'result' => array( 'synced' => true ) ) );
}
if ( 'POST' === $method && '/v1/dps/objects/sync' === $path ) {
	mk_auth( 'tenant_admin' );
	mk_json( 200, array( 'status' => 'succeeded' ) );
}
if ( 'POST' === $method && preg_match( '#^/v1/credentials/([\w-]+)/dps-status/check$#', $path, $m ) ) {
	mk_auth( 'tenant_admin' );
	$c = $state['creds'][ $m[1] ] ?? null;
	if ( ! $c || 'active' !== $c['status'] ) {
		mk_error( 404, 'NOT_FOUND', 'Реквізити підпису' );
	}
	$reg = 'registered' === $c['registry'] || ! mk_flag( 'not_registered' ) ? 'registered' : 'not_registered';
	mk_json( 200, array( 'credentialRef' => $m[1], 'status' => array( 'cabinetAccess' => array( 'ok' => true ), 'registry' => array( 'status' => $reg ) ) ) );
}
if ( 'POST' === $method && '/v1/kep-notices' === $path ) {
	mk_auth( 'tenant_admin' );
	mk_need_mfa();
	mk_sign_with();
	if ( empty( $body['signers'][0]['taxId'] ) || empty( $body['phone'] ) ) {
		mk_error( 422, 'VALIDATION_ERROR', 'signers, phone' );
	}
	$id = mk_form_new( 'notice', array( 'signWith' => $body['signWith'], 'signers' => $body['signers'] ) );
	mk_json( 201, array( 'id' => $id, 'status' => 'confirmed' ) );
}
if ( 'POST' === $method && '/v1/trade-points' === $path ) {
	mk_auth( 'tenant_admin' );
	mk_need_mfa();
	mk_sign_with();
	foreach ( array( 'name', 'katottg', 'street', 'building', 'objectTypeCode' ) as $f ) {
		if ( empty( $body[ $f ] ) ) {
			mk_error( 422, 'VALIDATION_ERROR', $f );
		}
	}
	if ( ! preg_match( '/^UA\d{17}$/', $body['katottg'] ) ) {
		mk_error( 422, 'VALIDATION_ERROR', 'katottg' );
	}
	foreach ( $state['points'] as $p ) {
		if ( $p['key'] === $body['katottg'] . '|' . $body['street'] . '|' . $body['building'] ) {
			mk_error( 409, 'TRADE_POINT_EXISTS', 'Така господарська одиниця вже є', array( 'tradePointId' => $p['id'] ) );
		}
	}
	$id                     = mk_form_new( 'point', array( 'name' => $body['name'] ) );
	$state['points'][ $id ] = array( 'id' => $id, 'name' => $body['name'], 'address' => ( $body['settlement'] ?? '' ) . ', ' . $body['street'] . ', ' . $body['building'], 'status' => 'confirmed', 'source' => 'form', 'key' => $body['katottg'] . '|' . $body['street'] . '|' . $body['building'], 'dps' => array() );
	mk_json( 201, mk_point_view( $state['points'][ $id ] ) );
}
if ( 'GET' === $method && '/v1/trade-points' === $path ) {
	mk_auth();
	mk_json( 200, array( 'tradePoints' => array_values( array_map( 'mk_point_view', $state['points'] ) ) ) );
}
if ( 'POST' === $method && preg_match( '#^/v1/trade-points/([0-9a-f-]+)/close$#', $path, $m ) ) {
	mk_auth( 'tenant_admin' );
	mk_need_mfa();
	mk_sign_with();
	$point = $state['points'][ $m[1] ] ?? null;
	if ( ! $point ) {
		mk_error( 404, 'NOT_FOUND', 'Господарську одиницю не знайдено' );
	}
	foreach ( $point['dps'] as $d ) {
		if ( empty( $d['closed'] ) ) {
			mk_error( 409, 'TRADE_POINT_HAS_REGISTRARS', 'Спершу закрийте всі каси господарської одиниці' );
		}
	}
	$id = mk_form_new( 'point_close', array( 'tradePointId' => $m[1] ) );
	mk_json( 201, array( 'id' => $id, 'status' => 'confirmed' ) );
}
if ( 'POST' === $method && '/v1/registrations' === $path ) {
	mk_auth( 'tenant_admin' );
	mk_need_mfa();
	mk_sign_with();
	$point = $state['points'][ $body['tradePointId'] ?? '' ] ?? null;
	if ( ! $point || 'registered' !== ( $state['forms'][ $point['id'] ]['status'] ?? '' ) ) {
		mk_error( 409, 'TRADE_POINT_NOT_REGISTERED', 'Господарську одиницю ще не зареєстровано в ДПС' );
	}
	if ( 'cancel' !== ( $body['action'] ?? 'register' ) && mk_flag( 'exists' ) && $point['dps'] ) {
		mk_error( 409, 'REGISTRAR_ALREADY_REGISTERED_AT_DPS', 'Така каса вже є в ДПС', array( 'fiscalNumber' => $point['dps'][0]['fiscalNumber'] ) );
	}
	$id = mk_form_new( 'registration', array( 'tradePointId' => $point['id'], 'action' => $body['action'] ?? 'register', 'name' => $body['name'] ?? 'MasterKasa', 'fiscalNumber' => $body['fiscalNumber'] ?? null ) );
	mk_json( 201, array( 'id' => $id, 'status' => 'confirmed' ) );
}
if ( 'POST' === $method && '/v1/signer-registrations' === $path ) {
	mk_auth( 'tenant_admin' );
	mk_need_mfa();
	mk_sign_with();
	$type = $body['signerType'] ?? 'cashier';
	foreach ( $state['forms'] as $f ) {
		if ( 'signer' === $f['kind'] && $f['credentialRef'] === ( $body['credentialRef'] ?? '' ) && 'registered' === $f['status'] && 'revoke' !== $type && 'revoke' !== $f['signerType'] ) {
			mk_error( 409, 'SIGNER_REGISTRATION_EXISTS', 'Сертифікат уже в реєстрі' );
		}
	}
	$id = mk_form_new( 'signer', array( 'credentialRef' => $body['credentialRef'] ?? '', 'signerType' => $type ) );
	mk_json( 201, array( 'id' => $id, 'status' => 'confirmed' ) );
}
if ( preg_match( '#^/v1/(trade-points|trade-point-requests|registrations|signer-registrations|kep-notices)/([0-9a-f-]+)(/submit)?$#', $path, $m ) && isset( $state['forms'][ $m[2] ] ) ) {
	$f = &$state['forms'][ $m[2] ];
	if ( MK_FORM_KINDS[ $m[1] ] !== $f['kind'] ) {
		mk_error( 404, 'NOT_FOUND', 'Заяву не знайдено' );
	}
	if ( 'POST' === $method && ! empty( $m[3] ) ) {
		mk_auth( 'tenant_admin' );
		mk_need_mfa();
		if ( ! $state['pinned'] ) {
			mk_error( 409, 'SITE_OWNER_NOT_PINNED', 'Заяви до ДПС подаються після закріплення власника' );
		}
		if ( 'confirmed' === $f['status'] ) {
			$f['status'] = 'submitted';
		}
		mk_json( 200, array( 'submission' => array( 'id' => 'sub-' . substr( $f['id'], 0, 8 ), 'status' => $f['status'] ), 'job' => array( 'status' => 'succeeded' ) ) );
	}
	if ( 'GET' === $method ) {
		mk_auth();
		if ( 'submitted' === $f['status'] ) {
			$f['polls']++;
			if ( $f['polls'] >= 2 ) {
				if ( mk_flag( 'reject' ) ) {
					$f['status']  = 'rejected';
					$f['receipt'] = "КВИТАНЦІЯ №2\nДокумент не прийнято: Mock-відмова ДПС";
				} else {
					$f['status']  = 'point_close' === $f['kind'] ? 'closed' : 'registered';
					$f['receipt'] = "КВИТАНЦІЯ №2\nДокумент прийнято";
					mk_form_registered( $f );
				}
			}
		}
		mk_json( 200, array( 'id' => $f['id'], 'status' => $f['status'], 'fiscalNumber' => $f['fiscalNumber'], 'receipt' => $f['receipt'] ) );
	}
}
function mk_reg_find( $fn ) {
	global $state;
	if ( $state['registrar'] && $state['registrar']['fn'] === $fn ) {
		return array( 'id' => $state['registrar']['id'], 'fn' => $fn, 'env' => 'local', 'taxGroups' => array( array( 'letter' => 'Б', 'name' => 'Без ПДВ', 'type' => 0, 'prc' => '0.00' ) ), 'credentialRef' => null );
	}
	return $state['regs'][ $fn ] ?? null;
}
if ( 'GET' === $method && preg_match( '#^/v1/registrars/(\d+)/state$#', $path, $m ) ) {
	mk_auth();
	$r = mk_reg_find( $m[1] );
	if ( ! $r ) {
		mk_error( 404, 'REGISTRAR_NOT_FOUND', 'Касу не знайдено' );
	}
	$last  = $state['shifts'][ $m[1] ][0] ?? null;
	$shift = $last && 'open' === $last['status'] ? array( 'id' => $last['id'], 'status' => 'open', 'opened_at' => $last['openedAt'] ) : null;
	mk_json( 200, array( 'registrarId' => $r['id'], 'fiscalNumber' => $m[1], 'environment' => $r['env'], 'status' => 'ready', 'taxGroups' => $r['taxGroups'], 'shift' => $shift, 'dpsAvailable' => true, 'signer' => $r['credentialRef'] ? array( 'credentialRef' => $r['credentialRef'] ) : null ) );
}
if ( 'POST' === $method && preg_match( '#^/v1/registrars/(\d+)/shifts/(open|close)$#', $path, $m ) ) {
	mk_auth();
	$r = mk_reg_find( $m[1] );
	if ( ! $r ) {
		mk_error( 404, 'REGISTRAR_NOT_FOUND', 'Касу не знайдено' );
	}
	$list = $state['shifts'][ $m[1] ] ?? array();
	$open = $list && 'open' === $list[0]['status'];
	if ( 'open' === $m[2] ) {
		if ( $open ) {
			mk_error( 409, 'SHIFT_ALREADY_OPEN', 'Зміну вже відкрито', array( 'openedAt' => $list[0]['openedAt'] ) );
		}
		array_unshift( $list, array( 'id' => mk_uuid(), 'status' => 'open', 'number' => count( $list ) + 1, 'openedAt' => gmdate( 'c' ), 'closedAt' => null ) );
	} else {
		if ( ! $open ) {
			mk_error( 409, 'SHIFT_NOT_OPEN', 'Зміну не відкрито' );
		}
		$list[0]['status']   = 'closed';
		$list[0]['closedAt'] = gmdate( 'c' );
	}
	$state['shifts'][ $m[1] ] = $list;
	mk_json( 200, array( 'status' => 'succeeded', 'result' => array( 'openedAt' => $list[0]['openedAt'], 'closedAt' => $list[0]['closedAt'] ) ) );
}
if ( 'GET' === $method && preg_match( '#^/v1/registrars/(\d+)/shifts$#', $path, $m ) ) {
	mk_auth();
	$limit = max( 1, (int) ( $_GET['limit'] ?? 30 ) );
	mk_json( 200, array( 'shifts' => array_slice( $state['shifts'][ $m[1] ] ?? array(), 0, $limit ) ) );
}
if ( 'GET' === $method && ( preg_match( '#^/v1/registrars/(\d+)/shifts/current/text$#', $path, $m ) || preg_match( '#^/v1/shifts/([0-9a-f-]+)/text$#', $path, $m ) ) ) {
	mk_auth();
	mk_log( '200' );
	mk_save();
	header( 'content-type: text/plain; charset=utf-8' );
	echo false !== strpos( $path, '/current/' ) ? "X-ЗВІТ\nНЕ Є ФІСКАЛЬНИМ ДОКУМЕНТОМ\nПродажі 0.00\n" : "Z-ЗВІТ\nФІСКАЛЬНИЙ ЗВІТНИЙ ЧЕК\nПродажі 0.00\n";
	exit;
}
if ( 'PUT' === $method && preg_match( '#^/v1/registrars/(\d+)/tax-groups$#', $path, $m ) ) {
	mk_auth( 'tenant_admin' );
	mk_need_mfa();
	if ( '' === $idem ) {
		mk_error( 422, 'IDEMPOTENCY_KEY_REQUIRED', 'Idempotency-Key обов’язковий' );
	}
	$r = $state['regs'][ $m[1] ] ?? null;
	if ( ! $r ) {
		mk_error( 404, 'REGISTRAR_NOT_FOUND', 'Касу не знайдено' );
	}
	if ( ! empty( $state['shifts'][ $m[1] ] ) && 'open' === $state['shifts'][ $m[1] ][0]['status'] ) {
		mk_error( 409, 'REGISTRAR_TAX_GROUPS_BUSY', 'Групи змінюються лише між змінами', array( 'reasons' => array( 'shift_open' ) ) );
	}
	$state['regs'][ $m[1] ]['taxGroups'] = $body['taxGroups'];
	$state['regs'][ $m[1] ]['letters']   = array_column( $body['taxGroups'], 'letter' );
	$state['taxgroup_puts']              = ( $state['taxgroup_puts'] ?? 0 ) + 1;
	mk_json( 200, array( 'status' => 'succeeded', 'result' => array( 'taxGroups' => $body['taxGroups'] ) ) );
}
if ( 'POST' === $method && preg_match( '#^/v1/registrars/(\d+)/signer$#', $path, $m ) ) {
	mk_auth( 'tenant_admin' );
	mk_need_mfa();
	if ( ! isset( $state['regs'][ $m[1] ] ) ) {
		mk_error( 409, 'REGISTRAR_NOT_FOUND', 'Тестовій касі підписанта не змінюють' );
	}
	$state['regs'][ $m[1] ]['credentialRef'] = (string) ( $body['credentialRef'] ?? '' );
	mk_json( 200, array( 'status' => 'succeeded', 'result' => array( 'registrarId' => $state['regs'][ $m[1] ]['id'] ) ) );
}
if ( 'POST' === $method && '/v1/principals' === $path ) {
	mk_auth( 'tenant_admin' );
	mk_need_mfa();
	$p = $body;
	unset( $p['kep'] );
	if ( 'auditor' !== ( $p['role'] ?? '' ) || array_diff( $p['scopes'] ?? array(), array( 'journal:read', 'archive:read', 'receipts:read', 'registrars:read' ) ) ) {
		mk_error( 422, 'SCOPES_EXCEED_ROLE', 'scopes' );
	}
	mk_kep( 'create_principal', $p );
	$id                         = mk_uuid();
	$state['principals'][ $id ] = array( 'role' => 'auditor', 'name' => $p['name'], 'revoked' => false );
	$key                        = mk_new_key( 'auditor', $id, (string) ( $p['label'] ?? 'auditor' ) );
	mk_json( 201, array( 'principalId' => $id, 'apiKey' => $key, 'keyId' => $state['keys'][ $key ]['keyId'], 'role' => 'auditor', 'expiresAt' => gmdate( 'c', time() + (int) ( $p['expiresInDays'] ?? 365 ) * 86400 ) ) );
}
if ( 'POST' === $method && preg_match( '#^/v1/principals/([0-9a-f-]{36})/keys$#', $path, $m ) && isset( $state['principals'][ $m[1] ] ) ) {
	mk_auth( 'tenant_admin' );
	mk_need_mfa();
	$params = array( 'principalId' => $m[1], 'label' => (string) ( $body['label'] ?? '' ) );
	if ( isset( $body['expiresInDays'] ) ) {
		$params['expiresInDays'] = (int) $body['expiresInDays'];
	}
	mk_kep( 'issue_api_key', $params );
	$key = mk_new_key( 'auditor', $m[1], $params['label'] );
	mk_json( 201, array( 'principalId' => $m[1], 'apiKey' => $key, 'keyId' => $state['keys'][ $key ]['keyId'], 'expiresAt' => gmdate( 'c', time() + (int) ( $body['expiresInDays'] ?? 365 ) * 86400 ) ) );
}
if ( 'POST' === $method && preg_match( '#^/v1/principals/([0-9a-f-]{36})/revoke$#', $path, $m ) ) {
	mk_auth( 'tenant_admin' );
	mk_need_mfa();
	$reason = (string) ( $body['reason'] ?? '' );
	if ( isset( $state['principals'][ $m[1] ] ) ) {
		mk_kep( 'revoke_principal', array( 'principalId' => $m[1], 'reason' => $reason ) );
		$state['principals'][ $m[1] ]['revoked'] = true;
	}
	foreach ( $state['keys'] as $k => $v ) {
		if ( $v['principal'] === $m[1] ) {
			$state['keys'][ $k ]['revoked'] = true;
		}
	}
	mk_json( 200, array( 'principalId' => $m[1], 'revoked' => true ) );
}
if ( 'GET' === $method && '/v1/dictionaries/katottg' === $path ) {
	mk_auth();
	$q = mb_strtolower( trim( (string) ( $_GET['q'] ?? '' ) ) );
	if ( mb_strlen( $q ) < 2 ) {
		mk_error( 422, 'VALIDATION_ERROR', 'q: min 2', array( 'fields' => array( array( 'path' => 'q', 'message' => 'min 2' ) ) ) );
	}
	$all = array(
		array( 'code' => 'UA80000000000093317', 'level' => 1, 'category' => 'K', 'categoryName' => 'місто зі спеціальним статусом', 'name' => 'Київ', 'region' => 'Київ', 'district' => null, 'community' => null ),
		array( 'code' => 'UA32000000000030281', 'level' => 1, 'category' => 'O', 'categoryName' => 'область', 'name' => 'Київська', 'region' => 'Київська', 'district' => null, 'community' => null ),
		array( 'code' => 'UA51040110010047523', 'level' => 4, 'category' => 'C', 'categoryName' => 'село', 'name' => 'Іванівка', 'region' => 'Одеська', 'district' => 'Березівський', 'community' => 'Іванівська' ),
		array( 'code' => 'UA65060150010012345', 'level' => 4, 'category' => 'C', 'categoryName' => 'село', 'name' => 'Іванівка', 'region' => 'Херсонська', 'district' => 'Генічеський', 'community' => 'Іванівська' ),
	);
	$hits = array_values( array_filter( $all, function ( $i ) use ( $q ) { return 0 === strpos( mb_strtolower( $i['name'] ), str_replace( array( "'", '’', 'ʼ' ), '', $q ) ); } ) );
	$state['katottg_calls'] = ( $state['katottg_calls'] ?? 0 ) + 1;
	mk_json( 200, array( 'items' => array_slice( $hits, 0, (int) ( $_GET['limit'] ?? 20 ) ) ) );
}

// ── Касса ────────────────────────────────────────────────────────────────
if ( 'GET' === $method && '/v1/registrars' === $path ) {
	mk_auth();
	$r   = $state['registrar'];
	$out = $r ? array( array( 'id' => $r['id'], 'fiscalNumber' => $r['fn'], 'localNumber' => '1', 'environment' => 'local', 'status' => 'active', 'active' => true, 'taxGroups' => array( array( 'letter' => 'Б', 'name' => 'Без ПДВ', 'type' => 0, 'prc' => '0.00' ) ) ) ) : array();
	foreach ( $state['regs'] as $p ) {
		$out[] = array( 'id' => $p['id'], 'fiscalNumber' => $p['fn'], 'localNumber' => $p['local'], 'environment' => 'production', 'status' => 'ready', 'active' => true, 'signer' => array( 'credentialRef' => $p['credentialRef'] ), 'taxGroups' => $p['taxGroups'] );
	}
	mk_json( 200, array( 'registrars' => $out ) );
}
if ( 'POST' === $method && '/v1/registrars' === $path ) {
	mk_auth( 'tenant_admin' );
	if ( '' === $idem ) {
		mk_error( 422, 'IDEMPOTENCY_KEY_REQUIRED', 'Idempotency-Key обов’язковий' );
	}
	if ( 'production' === ( $body['environment'] ?? '' ) ) {
		if ( ! $state['pinned'] ) {
			mk_error( 409, 'SITE_OWNER_NOT_PINNED', 'Фіскальні каси — після закріплення власника' );
		}
		$fn   = (string) ( $body['fiscalNumber'] ?? '' );
		$cred = $state['creds'][ $body['credentialRef'] ?? '' ] ?? null;
		if ( ! $cred || 'active' !== $cred['status'] ) {
			mk_error( 409, 'CREDENTIAL_INACTIVE', 'Реквізити підпису не активні' );
		}
		$known = false;
		foreach ( $state['points'] as $p ) {
			foreach ( $p['dps'] as $d ) {
				$known = $known || ( $d['fiscalNumber'] === $fn && empty( $d['closed'] ) );
			}
		}
		if ( ! $known || empty( $body['taxGroups'] ) || empty( $body['cashierName'] ) || '45384395' !== ( $body['tin'] ?? '' ) ) {
			mk_error( 422, 'VALIDATION_ERROR', 'Каса не з реєстру ДПС або невірні поля', array( 'body' => $body ) );
		}
		if ( isset( $state['regs'][ $fn ] ) ) {
			if ( $state['regs'][ $fn ]['credentialRef'] !== $body['credentialRef'] ) {
				mk_error( 409, 'REGISTRAR_SIGNER_CHANGE_REQUIRED', 'Касу підключено з іншими реквізитами підпису' );
			}
		} else {
			$state['regs'][ $fn ] = array( 'id' => mk_uuid(), 'fn' => $fn, 'local' => (string) $body['localNumber'], 'env' => 'production', 'credentialRef' => $body['credentialRef'], 'taxGroups' => $body['taxGroups'], 'letters' => array_column( $body['taxGroups'], 'letter' ) );
		}
		mk_json( 200, array( 'operationId' => 'op-' . bin2hex( random_bytes( 4 ) ), 'status' => 'succeeded', 'result' => array( 'registrarId' => $state['regs'][ $fn ]['id'] ) ) );
	}
	if ( 'local' !== ( $body['environment'] ?? '' ) || ! preg_match( '/^\d{8,10}$/', (string) ( $body['tin'] ?? '' ) ) || empty( $body['orgName'] ) || empty( $body['pointAddress'] ) || empty( $body['cashierName'] ) || empty( $body['taxGroups'] ) ) {
		mk_error( 422, 'VALIDATION_ERROR', 'Невірні поля каси', array( 'body' => $body ) );
	}
	if ( $state['registrar'] ) {
		mk_error( 409, 'LOCAL_REGISTRAR_EXISTS', 'У організації вже є тестова каса', array( 'registrarId' => $state['registrar']['id'], 'fiscalNumber' => $state['registrar']['fn'], 'localNumber' => '1' ) );
	}
	if ( $state['offer']['required'] && $state['offer']['restricted'] ) {
		mk_error( 409, 'OFFER_ACCEPT_REQUIRED', 'Нові каси доступні після прийняття чинної версії оферти', array( 'currentVersion' => '2026-12-01', 'connect' => '/connect?intent=offer' ), 'stop' );
	}
	$state['registrar'] = array( 'id' => mk_uuid(), 'fn' => '999999' . $body['tin'] . '01', 'letters' => array_column( $body['taxGroups'], 'letter' ) );
	mk_json( 200, array( 'operationId' => 'op-' . bin2hex( random_bytes( 4 ) ), 'status' => 'succeeded', 'type' => 'connect_registrar', 'registrarId' => $state['registrar']['id'], 'fiscalNumber' => $state['registrar']['fn'], 'environment' => 'local' ) );
}
if ( preg_match( '#^/v1/registrars/(\d+)/keys$#', $path, $m ) ) {
	mk_auth( 'tenant_admin' );
	if ( ! mk_reg_find( $m[1] ) ) {
		mk_error( 404, 'REGISTRAR_NOT_FOUND', 'Касу не знайдено' );
	}
	if ( 'GET' === $method ) {
		$keys = array();
		foreach ( $state['keys'] as $v ) {
			if ( 'operator' === $v['role'] ) {
				$keys[] = array( 'principalId' => $v['principal'], 'revokedAt' => $v['revoked'] ? gmdate( 'c' ) : null, 'keys' => array( array( 'keyId' => $v['keyId'], 'label' => $v['label'], 'revokedAt' => $v['revoked'] ? gmdate( 'c' ) : null ) ) );
			}
		}
		mk_json( 200, array( 'fiscalNumber' => $m[1], 'keys' => $keys ) );
	}
	mk_need_mfa();
	$params = array( 'fiscalNumber' => $m[1] );
	foreach ( array( 'label', 'cashierName' ) as $f ) {
		if ( isset( $body[ $f ] ) ) {
			$params[ $f ] = $body[ $f ];
		}
	}
	mk_kep( 'issue_registrar_key', $params );
	$key = mk_new_key( 'operator', mk_uuid(), $body['label'] ?? 'registrar:' . $m[1] );
	mk_json( 201, array( 'principalId' => $state['keys'][ $key ]['principal'], 'keyId' => $state['keys'][ $key ]['keyId'], 'apiKey' => $key, 'expiresAt' => $state['keys'][ $key ]['expires'], 'role' => 'operator' ) );
}

// ── Чеки ─────────────────────────────────────────────────────────────────
// Флаги e2e (POST /mock/flags): async (202 и опрос операции), funds (402, команда откатывается),
// unavailable (503, action retry), shift (409 SHIFT_CLOSING — отказ сохраняется под ключом), requisites (422 RECEIPT_REQUISITES_MISSING).
function mk_doc_view( $doc ) {
	return array( 'id' => $doc['id'], 'receiptId' => $doc['id'], 'status' => 'registered', 'deliveryStatus' => 'local', 'fiscalNumber' => $doc['fn'], 'localNumber' => $doc['n'], 'fiscalizationMode' => 'local', 'issuedAt' => $doc['at'], 'links' => array( 'dpsCheck' => 'https://cabinet.tax.gov.ua/cashregs/check?fn=' . $doc['fn'], 'qr' => '/v1/receipts/' . $doc['id'] . '/qr' ) );
}
function mk_issue( $id, $kind, $body ) {
	global $state;
	// Платная операция на фискальной кассе списывает с баланса 1.00 (ярус 1–100), когда период открыт
	// (/mock/pay или /mock/billing { period }); до этого сценарий стадий 3–7 работает без биллинга.
	$prod = false;
	foreach ( $state['regs'] ?? array() as $r ) {
		$prod = $prod || ( $r['id'] === ( $body['registrarId'] ?? '' ) );
	}
	if ( $prod && ! empty( $state['billing']['period'] ) ) {
		$state['billing']['period']['operations']++;
		$state['billing']['period']['charged'] += 100;
		mk_ledger_add( 'charge', -100, array( 'operationType' => $kind, 'ordinal' => $state['billing']['period']['operations'] ) );
	}
	$n                      = count( $state['docs'] ) + 1;
	$state['docs'][ $id ]   = array( 'id' => $id, 'kind' => $kind, 'fn' => 'TEST-' . $n, 'n' => $n, 'at' => gmdate( 'c' ), 'body' => $body );
	$warnings = ! empty( $body['delivery']['email'] ) && mk_flag( 'no_email_channel' ) ? array( array( 'code' => 'DELIVERY_CHANNEL_NOT_CONFIGURED', 'message' => 'Канал email не налаштовано', 'details' => array( 'channel' => 'email' ) ) ) : array();
	return array( 'receiptId' => $id, 'fiscalNumber' => 'TEST-' . $n, 'localNumber' => $n, 'issuedAt' => gmdate( 'c' ), 'fiscalizationMode' => 'local', 'deliveryStatus' => 'local', 'warnings' => $warnings );
}
function mk_command( $key, $hash, $mode, $fn ) {
	global $state;
	if ( isset( $state['commands'][ $key ] ) ) {
		$c = $state['commands'][ $key ];
		if ( $c['hash'] !== $hash ) {
			mk_error( 409, 'IDEMPOTENCY_CONFLICT', 'Idempotency-Key вже використано з іншим payload', array( 'operationId' => $c['op'] ), 'stop' );
		}
		if ( 'failed' === $c['status'] ) {
			mk_json( 409, $c['error'] + array( 'operationId' => $c['op'] ) );
		}
		$op = $state['ops'][ $c['op'] ];
		mk_json( 200, $op + array( 'replayed' => true ) );
	}
	if ( mk_flag( 'unavailable' ) ) {
		mk_error( 503, 'KASA_UNAVAILABLE', 'Сервіс тимчасово недоступний', null, 'retry' );
	}
	if ( mk_flag( 'funds' ) ) {
		// Платная операция списывается в транзакции приёма: при нехватке денег команда не создаётся.
		mk_error( 402, 'BILLING_INSUFFICIENT_FUNDS', 'Недостатньо коштів на балансі', array( 'available' => '0.50', 'required' => '1.20', 'currency' => 'UAH' ), 'stop' );
	}
	if ( mk_flag( 'requisites' ) ) {
		mk_error( 422, 'RECEIPT_REQUISITES_MISSING', 'Бракує реквізитів чека', array( 'issues' => array( array( 'path' => 'items[0].uktzed', 'rule' => 'UKTZED_REQUIRED', 'message' => 'Код УКТЗЕД обовʼязковий для підакцизного товару' ) ) ), 'fix' );
	}
	$op_id = 'op-' . bin2hex( random_bytes( 4 ) );
	if ( mk_flag( 'shift' ) ) {
		$err                       = array( 'code' => 'SHIFT_CLOSING', 'message' => 'Зміна закривається', 'action' => 'stop', 'status' => 'failed', 'user' => array( 'message' => 'Mock: зміна закривається', 'whatToDo' => null ) );
		$state['commands'][ $key ] = array( 'hash' => $hash, 'op' => $op_id, 'status' => 'failed', 'error' => $err );
		mk_json( 409, $err + array( 'operationId' => $op_id ) );
	}
	$result                    = $fn();
	$state['ops'][ $op_id ]    = array( 'operationId' => $op_id, 'status' => 'succeeded', 'result' => $result, 'polls' => 0 );
	$state['commands'][ $key ] = array( 'hash' => $hash, 'op' => $op_id, 'status' => 'ok' );
	// async — всегда 202; sync, не уложившийся в ожидание, Kasa тоже отдаёт 202 с operationId (флаг async).
	if ( mk_flag( 'async' ) ) {
		$state['ops'][ $op_id ]['status'] = 'queued';
		mk_json( 202, array( 'operationId' => $op_id, 'status' => 'queued', 'action' => 'wait', 'statusUrl' => '/v1/operations/' . $op_id, 'pollAfterMs' => 1000, 'receiptId' => $result['receiptId'] ) );
	}
	mk_json( 200, array( 'operationId' => $op_id, 'status' => 'succeeded', 'result' => $result, 'replayed' => false ) );
}
if ( 'POST' === $method && '/mock/flags' === $path ) {
	$state['flags'] = $body;
	mk_json( 200, $state['flags'] );
}
if ( 'POST' === $method && '/v1/receipts' === $path ) {
	mk_auth( 'operator' );
	if ( '' === $idem || $idem !== ( $body['id'] ?? '' ) ) {
		mk_error( 422, 'IDEMPOTENCY_KEY_REQUIRED', 'Idempotency-Key = id чека' );
	}
	$letters = $state['registrar']['letters'];
	$prod    = null;
	if ( ( $body['registrarId'] ?? '' ) !== $state['registrar']['id'] ) {
		foreach ( $state['regs'] as $p ) {
			if ( $p['id'] === ( $body['registrarId'] ?? '' ) ) {
				$prod = $p;
			}
		}
		if ( ! $prod ) {
			mk_error( 422, 'VALIDATION_ERROR', 'registrarId обовʼязковий' );
		}
		$letters = $prod['letters'];
		// autoOpenShift: першим чеком відкривається зміна.
		$list = $state['shifts'][ $prod['fn'] ] ?? array();
		if ( ! $list || 'open' !== $list[0]['status'] ) {
			array_unshift( $list, array( 'id' => mk_uuid(), 'status' => 'open', 'number' => count( $list ) + 1, 'openedAt' => gmdate( 'c' ), 'closedAt' => null ) );
			$state['shifts'][ $prod['fn'] ] = $list;
		}
	}
	if ( empty( $body['items'] ) || empty( $body['payments'] ) ) {
		mk_error( 422, 'VALIDATION_ERROR', 'items і payments обовʼязкові' );
	}
	$sum   = 0;
	$lines = 0;
	foreach ( $body['items'] as $item ) {
		foreach ( $item['taxLetters'] ?? array() as $l ) {
			if ( ! in_array( $l, $letters, true ) ) {
				mk_error( 422, 'RECEIPT_REQUISITES_MISSING', 'Невідома податкова група ' . $l );
			}
		}
		if ( ! preg_match( '/^\d+\.\d{2}$/', $item['price'] ) || ! preg_match( '/^\d+\.\d{3}$/', $item['quantity'] ) || mb_strlen( $item['name'] ) > 256 || strlen( $item['lineId'] ) > 64 ) {
			mk_error( 422, 'VALIDATION_ERROR', 'Невірний рядок', array( 'item' => $item ) );
		}
		$line = (int) round( (float) $item['price'] * 100 ) * (int) round( (float) $item['quantity'] );
		foreach ( $item['discounts'] ?? array() as $d ) {
			$line -= (int) round( (float) $d['sum'] * 100 );
		}
		$lines += $line;
	}
	foreach ( $body['payments'] as $pay ) {
		$sum += (int) round( (float) $pay['sum'] * 100 );
	}
	if ( $sum !== $lines ) {
		mk_error( 422, 'VALIDATION_ERROR', 'Сума оплат не дорівнює сумі рядків', array( 'lines' => $lines, 'payments' => $sum ) );
	}
	$hashed = $body;
	unset( $hashed['mode'] );
	mk_command( 'sale:' . $idem, md5( json_encode( $hashed ) ), $body['mode'] ?? 'sync', function () use ( $body ) {
		return mk_issue( $body['id'], 'sale', $body );
	} );
}
if ( 'POST' === $method && preg_match( '#^/v1/receipts/([0-9a-f-]+)/return$#', $path, $m ) ) {
	mk_auth( 'operator' );
	if ( '' === $idem ) {
		mk_error( 422, 'IDEMPOTENCY_KEY_REQUIRED', 'Idempotency-Key обовʼязковий' );
	}
	$sale = $state['docs'][ $m[1] ] ?? null;
	if ( ! $sale || 'sale' !== $sale['kind'] ) {
		mk_error( 404, 'NOT_FOUND', 'Чек продажу не знайдено' );
	}
	$by_line = array();
	foreach ( $sale['body']['items'] as $item ) {
		$by_line[ $item['lineId'] ] = $item;
	}
	foreach ( $body['lines'] ?? array() as $l ) {
		if ( ! isset( $by_line[ $l['lineId'] ] ) ) {
			mk_error( 422, 'RETURN_INVALID', 'Рядка ' . $l['lineId'] . ' немає в чеку продажу' );
		}
	}
	if ( empty( $body['payments'] ) || array_diff( array_keys( $body ), array( 'lines', 'payments', 'mode' ) ) ) {
		mk_error( 422, 'VALIDATION_ERROR', 'ReturnSchema: lines, payments, mode' );
	}
	mk_command( 'return:' . $idem, md5( json_encode( $body ) ), $body['mode'] ?? 'sync', function () use ( $body ) {
		return mk_issue( mk_uuid(), 'return', $body );
	} );
}
if ( 'GET' === $method && preg_match( '#^/v1/operations/([\w-]+)$#', $path, $m ) ) {
	mk_auth();
	$op = $state['ops'][ $m[1] ] ?? null;
	if ( ! $op ) {
		mk_error( 404, 'NOT_FOUND', 'Операцію не знайдено' );
	}
	$state['ops'][ $m[1] ]['polls']++;
	if ( 'queued' === $op['status'] ) {
		$state['ops'][ $m[1] ]['status'] = 'succeeded';
		mk_json( 200, array( 'operationId' => $m[1], 'status' => 'processing' ) );
	}
	mk_json( 200, array( 'operationId' => $m[1], 'status' => $op['status'], 'result' => $op['result'] ) );
}
if ( 'POST' === $method && preg_match( '#^/v1/operations/([\w-]+)/retry$#', $path, $m ) ) {
	mk_auth( 'operator' );
	mk_error( 409, 'RETRY_NOT_ALLOWED', 'Відмову повтор не усуває', array( 'reason' => 'code_not_retryable' ), 'stop' );
}
if ( 'GET' === $method && preg_match( '#^/v1/receipts/([0-9a-f-]+)$#', $path, $m ) ) {
	mk_auth();
	$doc = $state['docs'][ $m[1] ] ?? null;
	if ( ! $doc ) {
		mk_error( 404, 'NOT_FOUND', 'Чек не знайдено' );
	}
	mk_json( 200, mk_doc_view( $doc ) );
}
if ( 'POST' === $method && preg_match( '#^/v1/receipts/([0-9a-f-]+)/public-link$#', $path, $m ) ) {
	mk_auth();
	if ( ! isset( $state['docs'][ $m[1] ] ) ) {
		mk_error( 404, 'NOT_FOUND', 'Чек не знайдено' );
	}
	// Как в Kasa: без идемпотентности, новый токен на каждый вызов.
	$state['public_links'] = ( $state['public_links'] ?? 0 ) + 1;
	mk_json( 201, array( 'url' => '/public/receipts/tok-' . bin2hex( random_bytes( 3 ) ) ) );
}
if ( 'GET' === $method && preg_match( '#^/v1/receipts/([0-9a-f-]+)/qr$#', $path, $m ) ) {
	mk_auth();
	if ( ! isset( $state['docs'][ $m[1] ] ) ) {
		mk_error( 404, 'NOT_FOUND', 'Чек не знайдено' );
	}
	$state['qr_calls'] = ( $state['qr_calls'] ?? 0 ) + 1;
	mk_log( '200' );
	mk_save();
	// Kasa: ціль QR — публічна сторінка, якщо її видано, інакше перевірка в ДПС.
	header( 'x-masterkit-qr-target: ' . ( ( $state['public_links'] ?? 0 ) > 0 ? 'public' : 'dps' ) );
	header( 'content-type: image/png' );
	echo base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAH0AAAB9CAYAAACPgGwlAAAAAklEQVR4AewaftIAAANkSURBVO3BQY4bQQwEwSxi/v/ltM/EHhqNEVY2GRFAvoTKrSR0Kl0SOpVbSehUuiR8i2KNU6xxijVOscZ5+IHKpyXhVhI6lS4Jt5JwQuWWyqcloSvWOMUap1jjFGuch0NJuKVyKwmdyrdIQqdyKwm3VE4Ua5xijVOscYo1zsM/KAm3VLokTFKscYo1TrHGKdY4D/8xlS4JnUqXhE6lS8K/pljjFGucYo1TrHEeDql8M5UTKl0SOpUuCZ+m8mnFGqdY4xRrnGKN8/CDJHwzlS4JnUqXhE6lS0Kn0iXhVhJ+Q7HGKdY4xRqnWOM8KpOonFA5oXJC5VsUa5xijVOscYo1TgBpVLokfJrKiSR0KieS8GkqXRI+TeVEscYp1jjFGqdY48S/eFESTqh0STihciIJnUqXhE7lRBI6lRNJ6FRuJaFT6Yo1TrHGKdY4xRongDQqb0rCCZUuCbdUTiShU+mScEKlS8KbVLoknCjWOMUap1jjFGucAHJA5UQSOpVbSXiTyokknFDpknBCpUtCp3IrCV2xxinWOMUap1jjPCpdEroknFA5kYRO5YTKrST8D5Jwq1jjFGucYo1TrHECSKNyIgknVE4koVN5UxJOqJxIwgmVLgmdSpeETqVLQqfSFWucYo1TrHGKNU4AaVS6JJxQ6ZLwJpUuCZ3Km5JwQqVLwptUuiScKNY4xRqnWOMUa5yHQypdEm6pdEnoVLokdCpdEjqVE0m4lYROpUvCCZUTKl0SumKNU6xxijVOscYJII3KrSTcUrmVhE9T6ZLwaSpdEjqVE8Uap1jjFGucYo0T/+KLJaFTOZGEEypdEm6p3ErCCZVbxRqnWOMUa5xijfMk4VuodCpdEjqVTuVNKl0STiShUzmh0iXhVrHGKdY4xRqnWOM8/EDl05JwIglvSkKn0qm8SeVWEjqVW8Uap1jjFGucYo3zcCgJt1Q+LQmdyokkdCpdEk4k4U0qXRI6lRPFGqdY4xRrnGKN8/APUjmRhE6lS8JvUOmS0CXhRBJOFGucYo1TrHGKNc7DfyIJncqtJHQqXRI6lVsqXRJOqHRJ6Io1TrHGKdY4xRrn4ZDKb1DpkvAmlRNJuJWEN6ncKtY4xRqnWOMUa5wA8iVUuiR0Km9Kwi2VLgnfrFjjFGucYo1TrHH+AGCVe/n6EpIxAAAAAElFTkSuQmCC' );
	exit;
}
if ( 'GET' === $method && preg_match( '#^/v1/receipts/([0-9a-f-]+)/deliveries$#', $path, $m ) ) {
	mk_auth();
	$doc = $state['docs'][ $m[1] ] ?? null;
	if ( ! $doc ) {
		mk_error( 404, 'NOT_FOUND', 'Чек не знайдено' );
	}
	$list = array();
	if ( ! empty( $doc['body']['delivery']['email'] ) ) {
		$list[] = array( 'deliveryId' => 'dl-' . substr( $m[1], 0, 8 ), 'channel' => 'email', 'status' => mk_flag( 'email_failed' ) ? 'failed' : 'sent', 'attempts' => 1, 'sentAt' => gmdate( 'c' ), 'lastError' => mk_flag( 'email_failed' ) ? 'Mailbox unavailable' : null );
	}
	mk_json( 200, array( 'receiptId' => $m[1], 'deliveries' => $list ) );
}
if ( 'GET' === $method && preg_match( '#^/v1/receipts/([0-9a-f-]+)/text$#', $path, $m ) ) {
	mk_auth();
	$doc = $state['docs'][ $m[1] ] ?? null;
	if ( ! $doc ) {
		mk_error( 404, 'NOT_FOUND', 'Чек не знайдено' );
	}
	mk_log( '200' );
	mk_save();
	header( 'content-type: text/plain; charset=utf-8' );
	$lines = 'return' === $doc['kind'] ? "ВИДАТКОВИЙ ЧЕК\n" : '';
	foreach ( $doc['body']['items'] ?? array() as $item ) {
		$lines .= $item['name'] . "\n" . $item['quantity'] . ' x ' . $item['price'] . ' ' . implode( '', $item['taxLetters'] ) . "\n";
	}
	echo "      ТЕСТОВА КАСА — ЧЕК НЕ Є ФІСКАЛЬНИМ\n" . $lines . 'СУМА ' . ( $doc['body']['payments'][0]['sum'] ?? '' ) . "\nЧЕК " . $doc['fn'] . "\n";
	exit;
}

mk_error( 404, 'NOT_FOUND', 'Mock: no route ' . $method . ' ' . $path );
