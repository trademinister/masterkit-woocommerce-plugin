<?php
/**
 * Test receipt: 1.00 UAH in cash on the test register, without an order.
 *
 * The receipt_id identifier is generated and stored before the Kasa call and serves as the idempotency key: a
 * retry with the same id does not create a second receipt. The test register is local (no signature and no tax
 * service), so mode = sync: the result comes in the response.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Receipts;

use MasterKasa\Connection;
use MasterKasa\Crypto;
use MasterKasa\Install\Options;
use MasterKasa\Install\Schema;
use MasterKasa\Kasa\KasaException;

defined( 'ABSPATH' ) || exit;

/*
 * The plugin's own tables: WordPress has no API for them. The names are Schema constants passed with %i.
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * Issuing and checking a test receipt.
 */
final class TestReceipt {

	/** The trigger_source value of a test receipt. */
	const TRIGGER = 'test';

	/**
	 * Table name.
	 *
	 * @param string $name Table without prefixes.
	 * @return string
	 */
	private static function table( $name ) {
		global $wpdb;
		return Schema::table_name( $wpdb->prefix, $name );
	}

	/**
	 * Active register if it is a test one and ready, otherwise null.
	 *
	 * @return object|null
	 */
	public static function register() {
		global $wpdb;
		$settings = get_option( Options::SETTINGS );
		$id       = is_array( $settings ) && ! empty( $settings['active_register_id'] ) ? (int) $settings['active_register_id'] : 0;
		if ( ! $id ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table( 'registers' ), $id ) );
		if ( ! $row || 'LOCAL' !== $row->environment || 'READY' !== $row->status || null === Crypto::decrypt( $row->register_key_cipher ) ) {
			return null;
		}
		return $row;
	}

	/**
	 * Latest test receipts.
	 *
	 * @param int $limit How many.
	 * @return object[]
	 */
	public static function latest( $limit = 5 ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE trigger_source = %s ORDER BY id DESC LIMIT %d', self::table( 'receipts' ), self::TRIGGER, $limit ) );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Prints a test receipt.
	 *
	 * @return object|null Receipt row after the attempt (ISSUED, SUBMITTED or FAILED).
	 * @throws KasaException The test register is not ready.
	 */
	public static function issue() {
		global $wpdb;
		$register = self::register();
		if ( ! $register ) {
			throw new KasaException( 409, 'TEST_REGISTER_NOT_READY', 'The test register is not ready yet', 'fix' );
		}
		// Site copy or lost access: nothing is printed until the merchant decides what happened.
		if ( ! Connection::background_allowed() ) {
			$state = Connection::get();
			throw new KasaException( 409, $state && 'ACCESS_LOST' === $state->setup_status ? 'ACCESS_LOST' : 'SITE_URL_CHANGED', 'connection is paused', 'fix' );
		}
		$receipt_id = wp_generate_uuid4();
		$number     = 'TEST-' . strtoupper( base_convert( (string) time(), 10, 36 ) );
		$payload    = array(
			'id'          => $receipt_id,
			'items'       => array(
				array(
					'lineId'     => '1',
					'name'       => 'Тестовий товар (MasterKasa)',
					'unit'       => 'шт',
					'quantity'   => '1.000',
					'price'      => '1.00',
					'taxLetters' => array( (string) $register->default_tax_letter ),
				),
			),
			'payments'    => array(
				array(
					'means' => 'cash',
					'sum'   => '1.00',
				),
			),
			'externalRef' => $number,
			'metadata'    => array( 'test' => 'true' ),
			'mode'        => 'sync',
		);
		// The same processor as for order receipts: test register → mode sync, order_id = 0.
		$row = Repo::insert(
			array(
				'receipt_id'      => $receipt_id,
				'type'            => 'SALE',
				'order_id'        => 0,
				'order_number'    => $number,
				'refund_id'       => 0,
				// Uniqueness (order_id, type, refund_id, transaction_id): test receipts have no order.
				'transaction_id'  => 'test:' . $receipt_id,
				'register_id'     => (int) $register->id,
				'register_env'    => 'LOCAL',
				'trigger_source'  => self::TRIGGER,
				'status'          => 'PENDING',
				'total_kop'       => 100,
				'gateway'         => 'test',
				'payload'         => wp_json_encode( $payload ),
				'next_attempt_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		\MasterKasa\Events::log( 'receipt.pending', array( 'trigger' => 'test' ), $receipt_id );
		return $row ? Processor::process( (int) $row->id ) : null;
	}

	/**
	 * Checks a receipt accepted by Kasa without a result (202): a processor step.
	 *
	 * @param int $row_id Receipt row.
	 * @return object|null
	 */
	public static function refresh( $row_id ) {
		return Processor::process( (int) $row_id );
	}

	/**
	 * Receipt row.
	 *
	 * @param int $row_id ID.
	 * @return object|null
	 */
	public static function get( $row_id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table( 'receipts' ), $row_id ) );
		return is_object( $row ) ? $row : null;
	}
}
