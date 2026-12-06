<?php
/**
 * Invoice for topping up the Kasa balance.
 *
 * Kasa does not read Idempotency-Key on POST /v1/billing/invoices:
 * a repeated request creates a second invoice with a new number. The plugin protects against it:
 * - a lock for the duration of the request (a parallel click gets BILLING_INVOICE_BUSY);
 * - the same request (amount) within REPEAT_WINDOW returns the invoice already created;
 * - after a network error, first GET /v1/billing/invoices and a search for an invoice with the same amount
 * over the last LOOKBACK seconds, and only then a retry.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Billing;

use MasterKasa\Events;
use MasterKasa\Jobs;
use MasterKasa\Kasa\KasaException;
use MasterKasa\Receipts\Money;

defined( 'ABSPATH' ) || exit;

/**
 * Creating an invoice without duplicates.
 */
final class Invoices {

	/** Lock for the duration of the request, seconds. */
	const LOCK_TTL = 60;

	/** Transient of the last invoice (a repeat with the same amount returns that invoice). */
	const LAST = 'masterkasa_billing_last_invoice';

	/** Window in which a repeat with the same amount returns the invoice already created, seconds. */
	const REPEAT_WINDOW = 120;

	/** How far back to look for an invoice after a network error, seconds. */
	const LOOKBACK = 600;

	/** Kasa amount: Money = /^\d{1,13}(\.\d{1,2})?$/. */
	const AMOUNT = '/^\d{1,13}(\.\d{1,2})?$/';

	/**
	 * Amount from the form → "500.00" or null.
	 *
	 * @param string $raw Input ("500", "500,5", "1 000.00").
	 * @return string|null
	 */
	public static function normalize_amount( $raw ) {
		$s = str_replace( array( ' ', "\u{00A0}", ',' ), array( '', '', '.' ), trim( (string) $raw ) );
		if ( 1 !== preg_match( self::AMOUNT, $s ) ) {
			return null;
		}
		$kop = Money::to_kop( $s );
		return $kop > 0 ? Money::fmt2( $kop ) : null;
	}

	/**
	 * Find an invoice for the amount in the list, issued no earlier than $since.
	 *
	 * @param array<int,mixed> $invoices Kasa invoices.
	 * @param string           $amount   "500.00".
	 * @param int              $since    Unix time.
	 * @return array<string,mixed>|null
	 */
	public static function find_recent( array $invoices, $amount, $since ) {
		foreach ( $invoices as $inv ) {
			if ( ! is_array( $inv ) || 'issued' !== ( $inv['status'] ?? '' ) ) {
				continue;
			}
			$at = strtotime( (string) ( $inv['issuedAt'] ?? '' ) );
			if ( false !== $at && $at >= $since && Money::to_kop( $inv['amount'] ?? '0' ) === Money::to_kop( $amount ) ) {
				return $inv;
			}
		}
		return null;
	}

	/**
	 * Create an invoice (or return the one already created by the same request).
	 *
	 * @param string        $amount "500.00" (normalize_amount).
	 * @param callable|null $post   Sender (tests): function( string $amount ): array.
	 * @param callable|null $fetch_list   List (tests): function(): array.
	 * @return array{invoice:array<string,mixed>,created:bool}
	 * @throws KasaException Kasa error or a held lock (BILLING_INVOICE_BUSY).
	 */
	public static function create( $amount, $post = null, $fetch_list = null ) {
		$post       = $post ? $post : array( Client::class, 'create_invoice' );
		$fetch_list = $fetch_list ? $fetch_list : array( Client::class, 'invoices' );
		$last       = get_transient( self::LAST );
		if ( is_array( $last ) && isset( $last['amount'], $last['at'], $last['invoice'] ) && $last['amount'] === $amount && time() - (int) $last['at'] < self::REPEAT_WINDOW ) {
			return array(
				'invoice' => (array) $last['invoice'],
				'created' => false,
			);
		}
		if ( ! Jobs::lock( 'billing_invoice', self::LOCK_TTL ) ) {
			throw new KasaException( 409, 'BILLING_INVOICE_BUSY', 'Invoice request is already running', 'wait' );
		}
		try {
			$started = time();
			try {
				$invoice = (array) call_user_func( $post, $amount );
			} catch ( KasaException $e ) {
				if ( 0 !== $e->status && $e->status < 500 ) {
					throw $e;
				}
				// The response did not arrive: the invoice may have been created. Look for it first, then retry once.
				$found   = self::find_recent( (array) call_user_func( $fetch_list ), $amount, $started - self::LOOKBACK );
				$invoice = $found ? $found : (array) call_user_func( $post, $amount );
			}
			set_transient(
				self::LAST,
				array(
					'amount'  => $amount,
					'at'      => time(),
					'invoice' => $invoice,
				),
				self::REPEAT_WINDOW
			);
			Events::log(
				'billing.invoice_created',
				array(
					'number' => (string) ( $invoice['number'] ?? '' ),
					'amount' => $amount,
				)
			);
			return array(
				'invoice' => $invoice,
				'created' => true,
			);
		} finally {
			Jobs::unlock( 'billing_invoice' );
		}
	}
}
