<?php
/**
 * Register shifts: open, close (Z-report), X-report, shift journal, time of the last shift, register state.
 * Kasa itself opens the shift with the first receipt and closes it at 23:45; manual buttons are for when they are needed.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Registers;

use MasterKasa\Connection;
use MasterKasa\Crypto;
use MasterKasa\Events;
use MasterKasa\Kasa\Client;
use MasterKasa\Kasa\KasaException;
use MasterKasa\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Shifts.
 */
final class Shifts {

	/** Polling of a shift or groups operation: 20 times. */
	const OP_POLLS = 20;
	/** Length of the report text. */
	const REPORT_MAX = 20000;

	/**
	 * REST of the shift journal (the screen does not call Kasa when shown: the table comes with a separate request).
	 *
	 * @return void
	 */
	public static function init() {
		add_action(
			'rest_api_init',
			static function () {
				register_rest_route(
					'masterkasa/v1',
					'/shifts',
					array(
						'methods'             => 'GET',
						'callback'            => array( __CLASS__, 'rest' ),
						'permission_callback' => static function () {
							return current_user_can( \MasterKasa\Admin\Page::CAP );
						},
					)
				);
			}
		);
	}

	/**
	 * Shifts of the active register with the sales and returns totals of each.
	 *
	 * @return \WP_REST_Response
	 */
	public static function rest() {
		global $wpdb;
		$reg = Registry::active();
		if ( ! $reg || ! (int) $reg->connected ) {
			return new \WP_REST_Response(
				array(
					'ok'     => true,
					'shifts' => array(),
				),
				200
			);
		}
		try {
			$shifts = self::journal( $reg );
		} catch ( KasaException $e ) {
			return new \WP_REST_Response(
				array(
					'ok'     => false,
					'shifts' => array(),
				),
				200
			);
		}
		$oldest = time() - 30 * DAY_IN_SECONDS;
		foreach ( $shifts as $s ) {
			$t = $s['openedAt'] ? strtotime( $s['openedAt'] ) : false;
			if ( $t && $t < $oldest ) {
				$oldest = $t;
			}
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT type, total_kop, issued_at FROM %i WHERE register_id = %d AND status = %s AND issued_at >= %s', Store::t( 'receipts' ), (int) $reg->id, 'ISSUED', gmdate( 'Y-m-d H:i:s', $oldest ) ) );
		$rows = is_array( $rows ) ? $rows : array();
		foreach ( $shifts as $i => $s ) {
			$from  = $s['openedAt'] ? (int) strtotime( $s['openedAt'] ) : 0;
			$to    = $s['closedAt'] ? (int) strtotime( $s['closedAt'] ) : time();
			$sales = 0;
			$ret   = 0;
			foreach ( $rows as $r ) {
				$at = Store::ts( $r->issued_at );
				if ( $at >= $from && $at <= $to ) {
					if ( 'RETURN' === $r->type ) {
						$ret += (int) $r->total_kop;
					} else {
						$sales += (int) $r->total_kop;
					}
				}
			}
			$shifts[ $i ]['salesKop']   = (string) $sales;
			$shifts[ $i ]['returnsKop'] = (string) $ret;
			$shifts[ $i ]['openedText'] = $s['openedAt'] ? \MasterKasa\Admin\Page::date( Store::dt( $s['openedAt'] ) ) : '—';
			$shifts[ $i ]['closedText'] = $s['closedAt'] ? \MasterKasa\Admin\Page::date( Store::dt( $s['closedAt'] ) ) : '—';
		}
		return new \WP_REST_Response(
			array(
				'ok'     => true,
				'shifts' => $shifts,
			),
			200
		);
	}

	/**
	 * Register client: its own key (role operator, shifts:write); without it, the administrator key.
	 *
	 * @param object $reg Register.
	 * @return Client
	 */
	public static function client( $reg ) {
		$key = $reg->register_key_cipher ? Crypto::decrypt( (string) $reg->register_key_cipher ) : null;
		return null !== $key ? new Client( $key, null, 'register' ) : Connection::admin_client( false );
	}

	/**
	 * Shift state from GET /v1/registrars/:fn/state.
	 *
	 * @param mixed $state Response.
	 * @return string open | closed | unknown.
	 */
	public static function state_of( $state ) {
		if ( ! is_array( $state ) || ! array_key_exists( 'shift', $state ) ) {
			return 'unknown';
		}
		return is_array( $state['shift'] ) && 'open' === ( isset( $state['shift']['status'] ) ? $state['shift']['status'] : '' ) ? 'open' : 'closed';
	}

	/**
	 * Shift state of the register from the stored last_state.
	 *
	 * @param object $reg Register.
	 * @return string
	 */
	public static function stored_state( $reg ) {
		return $reg->last_state ? self::state_of( Store::json( $reg->last_state ) ) : 'unknown';
	}

	/**
	 * Read and store the register state (with the groups from Kasa).
	 *
	 * @param object      $reg    Register.
	 * @param Client|null $client Client.
	 * @return array<string,mixed>
	 * @throws KasaException Kasa is unavailable.
	 */
	public static function read_state( $reg, $client = null ) {
		$c      = $client ? $client : self::client( $reg );
		$state  = $c->get( '/v1/registrars/' . rawurlencode( (string) $reg->fiscal_number ) . '/state' );
		$groups = Registry::tax_groups_from_kasa( isset( $state['taxGroups'] ) ? $state['taxGroups'] : null );
		$fields = array(
			'last_state'    => wp_json_encode( $state ),
			'last_state_at' => Store::now(),
		);
		if ( $groups ) {
			$fields['tax_groups'] = wp_json_encode( $groups );
		}
		Store::update( 'registers', (int) $reg->id, $fields );
		return $state;
	}

	/**
	 * Time of the last shift (GET …/shifts?limit=1): /state knows only an open one. A failure does not break the action.
	 *
	 * @param object      $reg    Register.
	 * @param Client|null $client Client.
	 * @return void
	 */
	public static function refresh_times( $reg, $client = null ) {
		try {
			$c    = $client ? $client : self::client( $reg );
			$res  = $c->get( '/v1/registrars/' . rawurlencode( (string) $reg->fiscal_number ) . '/shifts', array( 'limit' => 1 ) );
			$last = isset( $res['shifts'][0] ) && is_array( $res['shifts'][0] ) ? $res['shifts'][0] : null;
			if ( ! $last || empty( $last['openedAt'] ) ) {
				return;
			}
			Store::update(
				'registers',
				(int) $reg->id,
				array(
					'shift_opened_at' => Store::dt( $last['openedAt'] ),
					'shift_closed_at' => 'closed' === ( isset( $last['status'] ) ? $last['status'] : '' ) ? Store::dt( isset( $last['closedAt'] ) ? $last['closedAt'] : null ) : null,
				)
			);
		} catch ( KasaException $e ) {
			Events::log( 'register.shift_times_failed', array( 'code' => $e->error_code ) );
		}
	}

	/**
	 * Wait for a 202 operation (up to 20 polls); a failed one throws an exception.
	 *
	 * @param Client              $client  Client.
	 * @param array<string,mixed> $res     202 response.
	 * @param string              $code    Default code.
	 * @return void
	 * @throws KasaException The operation failed.
	 */
	public static function wait_operation( $client, array $res, $code ) {
		if ( empty( $res['accepted'] ) || empty( $res['operationId'] ) ) {
			return;
		}
		for ( $i = 0; $i < self::OP_POLLS; $i++ ) {
			usleep( 1000 * max( 250, isset( $res['pollAfterMs'] ) ? (int) $res['pollAfterMs'] : 1000 ) );
			$op = $client->get( '/v1/operations/' . rawurlencode( (string) $res['operationId'] ) );
			$st = isset( $op['status'] ) ? (string) $op['status'] : '';
			if ( 'succeeded' === $st ) {
				return;
			}
			if ( in_array( $st, array( 'failed', 'cancelled', 'needs_attention' ), true ) ) {
				$err = isset( $op['error'] ) && is_array( $op['error'] ) ? $op['error'] : array();
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception text is not printed: the screen uses Messages::for_exception().
				throw new KasaException( 409, isset( $err['code'] ) ? (string) $err['code'] : $code, isset( $err['message'] ) ? (string) $err['message'] : 'operation failed', 'needs_attention' === $st ? 'reconcile' : 'fix', isset( $err['details'] ) ? $err['details'] : null );
			}
		}
	}

	/**
	 * Open or close a shift. The goal is the shift state, not the fact of the command: if the register is already
	 * in it (Kasa opened it with the first receipt or closed it at 23:45), there is no error.
	 *
	 * @param int  $id   Register.
	 * @param bool $open Open it.
	 * @return string Shift state.
	 * @throws KasaException Wrong state.
	 */
	public static function set( $id, $open ) {
		$reg = Registry::get( $id );
		if ( ! $reg->registrar_id || ! (int) $reg->connected || 'READY' !== $reg->status ) {
			throw new KasaException( 409, 'REGISTER_NOT_READY', 'register is not connected', 'fix' );
		}
		$client  = self::client( $reg );
		$fn      = rawurlencode( (string) $reg->fiscal_number );
		$failure = null;
		try {
			$res = $client->post(
				'/v1/registrars/' . $fn . '/shifts/' . ( $open ? 'open' : 'close' ),
				array(
					'body'            => array( 'mode' => 'sync' ),
					'idempotency_key' => 'shift-' . ( $open ? 'open' : 'close' ) . ':' . $reg->registrar_id . ':' . time(),
					'timeout'         => 60,
				)
			);
			self::wait_operation( $client, $res, 'SHIFT_COMMAND_FAILED' );
		} catch ( KasaException $e ) {
			$failure = $e;
		}
		$shift = 'unknown';
		try {
			$shift = self::state_of( self::read_state( $reg, $client ) );
		} catch ( KasaException $e ) {
			Events::log( 'register.state_failed', array( 'code' => $e->error_code ) );
		}
		self::refresh_times( $reg, $client );
		$goal = $open ? 'open' : 'closed';
		Events::log(
			'register.shift_changed',
			array(
				'fiscalNumber' => (string) $reg->fiscal_number,
				'action'       => $open ? 'open' : 'close',
				'shift'        => $shift,
				'alreadyThere' => null !== $failure && $shift === $goal,
			)
		);
		if ( $shift === $goal ) {
			return $shift;
		}
		if ( null !== $failure ) {
			throw $failure;
		}
		return $shift;
	}

	/**
	 * Close the shift before disconnecting the signature (administrator key, scope shifts:write).
	 *
	 * @param object $reg Register.
	 * @return void
	 * @throws KasaException Kasa refused.
	 */
	public static function close_for_disconnect( $reg ) {
		Connection::admin_client( false )->post(
			'/v1/registrars/' . rawurlencode( (string) $reg->fiscal_number ) . '/shifts/close',
			array(
				'body'            => array( 'mode' => 'sync' ),
				'idempotency_key' => 'shift-close:' . $reg->registrar_id . ':disconnect:' . time(),
				'timeout'         => 60,
			)
		);
	}

	/**
	 * Register shifts for the journal.
	 *
	 * @param object $reg   Register.
	 * @param int    $limit At most.
	 * @return array<int,array{id:string|null,status:string,number:string|null,openedAt:string|null,closedAt:string|null}>
	 * @throws KasaException Kasa is unavailable.
	 */
	public static function journal( $reg, $limit = 30 ) {
		$res = self::client( $reg )->get( '/v1/registrars/' . rawurlencode( (string) $reg->fiscal_number ) . '/shifts', array( 'limit' => (int) $limit ) );
		$out = array();
		foreach ( isset( $res['shifts'] ) && is_array( $res['shifts'] ) ? $res['shifts'] : array() as $s ) {
			if ( ! is_array( $s ) ) {
				continue;
			}
			$id    = isset( $s['id'] ) ? (string) $s['id'] : ( isset( $s['shiftId'] ) ? (string) $s['shiftId'] : null );
			$out[] = array(
				'id'       => $id,
				'status'   => 'open' === ( isset( $s['status'] ) ? $s['status'] : '' ) ? 'open' : 'closed',
				'number'   => isset( $s['number'] ) ? (string) $s['number'] : null,
				'openedAt' => isset( $s['openedAt'] ) ? (string) $s['openedAt'] : null,
				'closedAt' => isset( $s['closedAt'] ) ? (string) $s['closedAt'] : null,
			);
		}
		return $out;
	}

	/**
	 * Report text: Z of a closed shift or X of the current one (Kasa returns a ready tape).
	 *
	 * @param object      $reg      Register.
	 * @param string|null $shift_id Shift; null means the current one.
	 * @return string
	 * @throws KasaException Kasa is unavailable.
	 */
	public static function report_text( $reg, $shift_id ) {
		$path = $shift_id
			? '/v1/shifts/' . rawurlencode( (string) $shift_id ) . '/text'
			: '/v1/registrars/' . rawurlencode( (string) $reg->fiscal_number ) . '/shifts/current/text';
		return mb_substr( self::client( $reg )->text( $path ), 0, self::REPORT_MAX );
	}
}
