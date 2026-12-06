<?php
/**
 * KATOTTG directory for the settlement field of the wizard: the plugin REST masterkasa/v1/katottg
 * proxies GET /v1/dictionaries/katottg (the browser does not call Kasa). The response is cached for a day.
 *
 * Search and ranking are done by Kasa,
 * the plugin has no table of its own and no XLSX import.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Dictionaries;

use MasterKasa\Admin\Page;
use MasterKasa\Connection;
use MasterKasa\Kasa\KasaException;

defined( 'ABSPATH' ) || exit;

/**
 * Directory of administrative units (KATOTTG).
 */
final class Katottg {

	/** REST namespace. */
	const NS = 'masterkasa/v1';
	/** Cache, s. */
	const TTL = DAY_IN_SECONDS;
	/** Maximum results. */
	const LIMIT = 20;

	/**
	 * Route.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	/**
	 * Route registration.
	 *
	 * @return void
	 */
	public static function routes() {
		register_rest_route(
			self::NS,
			'/katottg',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'handle' ),
				'permission_callback' => static function () {
					return current_user_can( Page::CAP );
				},
				'args'                => array(
					'q' => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
	}

	/**
	 * Path "region · district · community" without repeating the name.
	 *
	 * @param array<string,mixed> $item Kasa entry.
	 * @return string
	 */
	public static function path( array $item ) {
		$name = isset( $item['name'] ) ? (string) $item['name'] : '';
		$out  = array();
		foreach ( array( 'region', 'district', 'community' ) as $k ) {
			$v = isset( $item[ $k ] ) && is_string( $item[ $k ] ) ? trim( $item[ $k ] ) : '';
			if ( '' !== $v && $v !== $name && ! in_array( $v, $out, true ) ) {
				$out[] = $v;
			}
		}
		return implode( ' · ', $out );
	}

	/**
	 * Search: a q shorter than 2 characters gives an empty result without a request; a Kasa error gives an empty result and a message.
	 *
	 * @param string $q Query.
	 * @return array{hits:array<int,array{code:string,category:string,name:string,path:string}>,error?:string}
	 */
	public static function search( $q ) {
		$q = trim( preg_replace( '/\s+/u', ' ', (string) $q ) );
		if ( mb_strlen( $q ) < 2 ) {
			return array( 'hits' => array() );
		}
		$key    = 'masterkasa_katottg_' . md5( mb_strtolower( $q ) );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return array( 'hits' => $cached );
		}
		try {
			$res = Connection::admin_client( false )->get(
				'/v1/dictionaries/katottg',
				array(
					'q'     => mb_substr( $q, 0, 128 ),
					'limit' => self::LIMIT,
				)
			);
		} catch ( KasaException $e ) {
			return array(
				'hits'  => array(),
				'error' => $e->merchant_message(),
			);
		}
		$hits = array();
		foreach ( isset( $res['items'] ) && is_array( $res['items'] ) ? $res['items'] : array() as $item ) {
			if ( is_array( $item ) && ! empty( $item['code'] ) ) {
				$hits[] = array(
					'code'     => (string) $item['code'],
					'category' => isset( $item['category'] ) ? (string) $item['category'] : '',
					'name'     => isset( $item['name'] ) ? (string) $item['name'] : '',
					'path'     => self::path( $item ),
				);
			}
		}
		set_transient( $key, $hits, self::TTL );
		return array( 'hits' => $hits );
	}

	/**
	 * REST handler.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function handle( $request ) {
		return new \WP_REST_Response( self::search( (string) $request->get_param( 'q' ) ), 200 );
	}
}
