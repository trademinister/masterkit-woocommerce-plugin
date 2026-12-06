<?php
/**
 * Invoice QR: the plugin REST proxies GET /v1/billing/invoices/:id/qr.svg with the site key
 * (the merchant's browser does not call Kasa). The screen shows it with an <img> tag, so a script inside
 * the SVG does not run; when the address is opened directly, Content-Security-Policy forbids it.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Billing;

use MasterKasa\Admin\Page;
use MasterKasa\Connection;
use MasterKasa\Kasa\KasaException;

defined( 'ABSPATH' ) || exit;

/**
 * Route masterkasa/v1/billing/invoices/<id>/qr.svg.
 */
final class Rest {

	/** Prefix of the invoice QR transient (the organization and the invoice id are in the md5). */
	const QR_PREFIX = 'masterkasa_inv_qr_';

	/** Route. */
	const ROUTE = '/billing/invoices/(?P<id>[A-Za-z0-9_-]{1,64})/qr.svg';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action(
			'rest_api_init',
			static function () {
				register_rest_route(
					'masterkasa/v1',
					self::ROUTE,
					array(
						'methods'             => 'GET',
						'callback'            => array( __CLASS__, 'handle' ),
						'permission_callback' => static function () {
							return current_user_can( Page::CAP );
						},
					)
				);
			}
		);
		add_filter( 'rest_pre_serve_request', array( __CLASS__, 'serve_svg' ), 10, 4 );
	}

	/**
	 * Image address for <img> (REST cookie authentication: the nonce is in the address).
	 *
	 * @param string $id Invoice.
	 * @return string
	 */
	public static function url( $id ) {
		return add_query_arg( '_wpnonce', wp_create_nonce( 'wp_rest' ), rest_url( 'masterkasa/v1/billing/invoices/' . rawurlencode( (string) $id ) . '/qr.svg' ) );
	}

	/**
	 * SVG from Kasa (one hour in a transient, like the Kasa cache-control).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function handle( $request ) {
		$id  = (string) $request->get_param( 'id' );
		$row = Connection::get();
		$key = self::QR_PREFIX . md5( ( $row ? (string) $row->tenant_id : '' ) . '|' . $id );
		$svg = get_transient( $key );
		if ( ! is_string( $svg ) || '' === $svg ) {
			try {
				$svg = Client::invoice_qr_svg( $id );
			} catch ( KasaException $e ) {
				return new \WP_Error( 'masterkasa_qr', $e->error_code, array( 'status' => 502 ) );
			}
			if ( false === stripos( $svg, '<svg' ) ) {
				return new \WP_Error( 'masterkasa_qr', 'NOT_SVG', array( 'status' => 502 ) );
			}
			set_transient( $key, $svg, HOUR_IN_SECONDS );
		}
		$res = new \WP_REST_Response( $svg, 200 );
		$res->header( 'Content-Type', 'image/svg+xml; charset=utf-8' );
		$res->header( 'Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'" );
		$res->header( 'X-Content-Type-Options', 'nosniff' );
		$res->header( 'Cache-Control', 'private, max-age=3600' );
		return $res;
	}

	/**
	 * Serve the SVG as is instead of a JSON string.
	 *
	 * @param bool  $served  Already served.
	 * @param mixed $result  Response.
	 * @param mixed $request Request.
	 * @param mixed $server  Server.
	 * @return bool
	 */
	public static function serve_svg( $served, $result, $request, $server ) {
		unset( $server );
		if ( $served || ! $request instanceof \WP_REST_Request || 1 !== preg_match( '#^/masterkasa/v1/billing/invoices/[^/]+/qr\.svg$#', (string) $request->get_route() ) ) {
			return $served;
		}
		if ( ! $result instanceof \WP_HTTP_Response || 200 !== $result->get_status() || ! is_string( $result->get_data() ) ) {
			return $served;
		}
		echo $result->get_data(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SVG from Kasa is served as an image (Content-Type image/svg+xml, CSP default-src 'none'); the screen shows it only with an <img> tag.
		return true;
	}
}
