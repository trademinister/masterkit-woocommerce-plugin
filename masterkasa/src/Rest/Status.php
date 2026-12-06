<?php
/**
 * REST masterkasa/v1/status: statuses of receipts in progress (log, card) and the setup state
 * (Overview), polled from admin.js. Only the plugin database is read, Kasa is not called.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Rest;

use MasterKasa\Admin\ListTable\Receipts as Table;
use MasterKasa\Admin\Page;
use MasterKasa\Connection;
use MasterKasa\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Status.
 */
final class Status {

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
					'/status',
					array(
						'methods'             => 'GET',
						'callback'            => array( __CLASS__, 'handle' ),
						'permission_callback' => static function () {
							return current_user_can( Page::CAP );
						},
						'args'                => array(
							'ids' => array(
								'type'              => 'string',
								'sanitize_callback' => 'sanitize_text_field',
							),
						),
					)
				);
			}
		);
	}

	/**
	 * Setup state for polling: one value both on the page and in the REST response (otherwise the Overview
	 * tab without a connection reloads endlessly).
	 *
	 * @param object|null $row Connection row.
	 * @return string
	 */
	public static function setup_of( $row ) {
		return $row ? (string) $row->setup_status : 'NONE';
	}

	/**
	 * Response: statuses of the requested receipts, the setup state, the number of receipts in progress.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function handle( $request ) {
		global $wpdb;
		$ids = array_slice( array_filter( array_map( 'absint', explode( ',', (string) $request->get_param( 'ids' ) ) ) ), 0, 100 );
		$out = array();
		foreach ( $ids as $id ) {
			$row = Store::get( 'receipts', $id );
			if ( $row ) {
				$out[ (string) $id ] = (string) $row->status;
			}
		}
		$row     = Connection::get();
		$waiting = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status IN (%s, %s, %s, %s)', Store::t( 'receipts' ), Table::IN_FLIGHT[0], Table::IN_FLIGHT[1], Table::IN_FLIGHT[2], Table::IN_FLIGHT[3] ) );
		return new \WP_REST_Response(
			array(
				'statuses' => (object) $out,
				'setup'    => self::setup_of( $row ),
				'waiting'  => $waiting,
			),
			200
		);
	}
}
