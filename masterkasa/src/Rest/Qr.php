<?php
/**
 * REST masterkasa/v1/receipts/<id>/qr: QR of an issued receipt from Kasa (GET
 * /v1/receipts/:id/qr?format=png&scale=4, with the register key); the link target is the
 * x-masterkit-qr-target header (public | dps). Cached in a transient for a day. Rendering the screen
 * does not call Kasa: the browser requests the image after the page is displayed.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Rest;

use MasterKasa\Admin\Page;
use MasterKasa\Connection;
use MasterKasa\Crypto;
use MasterKasa\Kasa\Client;
use MasterKasa\Kasa\KasaException;
use MasterKasa\Receipts\Links;
use MasterKasa\Receipts\Repo;
use MasterKasa\Store;

defined( 'ABSPATH' ) || exit;

/**
 * QR.
 */
final class Qr {

	/**
	 * Route.
	 *
	 * @return void
	 */
	public static function init() {
		add_action(
			'rest_api_init',
			static function () {
				register_rest_route(
					'masterkasa/v1',
					'/receipts/(?P<id>\d+)/qr',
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
	}

	/**
	 * QR: { ok, target, image (data URI), href } or { ok:false, href }, the link for checking the receipt
	 * in the tax service.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function handle( $request ) {
		$row = Repo::get( absint( $request->get_param( 'id' ) ) );
		if ( ! $row || 'ISSUED' !== $row->status ) {
			return new \WP_REST_Response( array( 'ok' => false ), 404 );
		}
		$links = Links::of( $row );
		$key   = 'masterkasa_qr_' . (int) $row->id;
		$hit   = get_transient( $key );
		if ( is_array( $hit ) ) {
			return new \WP_REST_Response( $hit, 200 );
		}
		$reg    = $row->register_id ? Store::get( 'registers', (int) $row->register_id ) : null;
		$secret = $reg && $reg->register_key_cipher ? Crypto::decrypt( (string) $reg->register_key_cipher ) : null;
		$client = null !== $secret ? new Client( $secret, null, 'register' ) : Connection::admin_client( false );
		try {
			$res = $client->binary(
				'/v1/receipts/' . rawurlencode( (string) ( $row->kasa_receipt_id ? $row->kasa_receipt_id : $row->receipt_id ) ) . '/qr',
				array(
					'format' => 'png',
					'scale'  => 4,
				),
				'image/png'
			);
		} catch ( KasaException $e ) {
			return new \WP_REST_Response(
				array(
					'ok'   => false,
					'href' => isset( $links['dpsCheck'] ) ? (string) $links['dpsCheck'] : null,
				),
				200
			);
		}
		$target = isset( $res['headers']['x-masterkit-qr-target'] ) && 'public' === $res['headers']['x-masterkit-qr-target'] ? 'public' : 'dps';
		$href   = 'public' === $target && ! empty( $links['public'] ) ? (string) $links['public'] : ( ! empty( $links['dpsCheck'] ) ? (string) $links['dpsCheck'] : ( isset( $links['public'] ) ? (string) $links['public'] : null ) );
		$out    = array(
			'ok'     => true,
			'target' => $target,
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PNG image for a data URI.
			'image'  => 'data:image/png;base64,' . base64_encode( $res['body'] ),
			'href'   => $href,
		);
		set_transient( $key, $out, DAY_IN_SECONDS );
		return new \WP_REST_Response( $out, 200 );
	}
}
