<?php
/**
 * Cache of the Kasa balance in an option: the screen shows it and does not call Kasa.
 *
 * Refreshed after a fiscal receipt (one job with a 60 s delay per series), after returning
 * from the offer page, on the billing.* webhook, every 15 minutes and with the Refresh button.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Billing;

use MasterKasa\Connection;
use MasterKasa\Events;
use MasterKasa\Install\Options;
use MasterKasa\Kasa\KasaException;
use MasterKasa\Receipts\Money;
use MasterKasa\Receipts\Queue;
use MasterKasa\Receipts\Repo;

defined( 'ABSPATH' ) || exit;

/**
 * Option masterkasa_billing_cache.
 */
final class Cache {

	/** Cache option. Created only after the first refresh on a connected site. */
	const OPTION = 'masterkasa_billing_cache';

	/** Job: refresh the cache (recurring every 15 min and a single one after a receipt). */
	const HOOK = 'masterkasa_billing_refresh';

	/** Refresh delay after a fiscal receipt: a series of receipts makes one request. */
	const AFTER_RECEIPT = 60;

	/** Period of the recurring refresh. */
	const EVERY = 900;

	/** How many invoices to keep in the cache, and for how many of the first ones to keep the text. */
	const INVOICES = 20;
	const TEXTS    = 5;

	/**
	 * Cache or an empty skeleton (without writing to the database).
	 *
	 * @return array<string,mixed>
	 */
	public static function get() {
		$c = get_option( self::OPTION );
		return is_array( $c ) ? $c + self::blank() : self::blank();
	}

	/**
	 * Empty cache.
	 *
	 * @return array<string,mixed>
	 */
	public static function blank() {
		return array(
			'overview'   => null,
			'ledger'     => array(),
			'cursor'     => null,
			'periods'    => array(),
			'invoices'   => array(),
			'texts'      => array(),
			'fetched_at' => null,
			'error'      => null,
		);
	}

	/**
	 * Write the cache (without autoload: the balance screen is not every page).
	 *
	 * @param array<string,mixed> $c Cache.
	 * @return void
	 */
	public static function put( array $c ) {
		if ( false === get_option( self::OPTION ) ) {
			add_option( self::OPTION, $c, '', false );
			return;
		}
		update_option( self::OPTION, $c, false );
	}

	/**
	 * Refresh everything from Kasa. Only on a connected site with valid access.
	 *
	 * @return bool Refreshed.
	 * @throws KasaException Kasa error (the Refresh button shows its text).
	 */
	public static function refresh() {
		if ( ! Connection::is_connected() || ! Connection::background_allowed() ) {
			return false;
		}
		$c        = self::get();
		$overview = Client::overview();
		$ledger   = Ledger::sync(
			is_array( $c['ledger'] ) ? $c['ledger'] : array(),
			$c['cursor'],
			static function ( $cursor ) {
				return Client::ledger( $cursor );
			}
		);
		$invoices = array_slice( Client::invoices(), 0, self::INVOICES );
		$texts    = is_array( $c['texts'] ) ? $c['texts'] : array();
		$keep     = array();
		foreach ( $invoices as $inv ) {
			$id = (string) ( $inv['invoiceId'] ?? '' );
			if ( '' === $id || count( $keep ) >= self::TEXTS ) {
				continue;
			}
			$keep[ $id ] = isset( $texts[ $id ] ) ? $texts[ $id ] : self::text_quietly( $id );
		}
		self::put(
			array(
				'overview'   => $overview,
				'ledger'     => $ledger['entries'],
				'cursor'     => $ledger['cursor'],
				'periods'    => Client::periods(),
				'invoices'   => $invoices,
				'texts'      => $keep,
				'fetched_at' => gmdate( 'c' ),
				'error'      => null,
			)
		);
		self::after_refresh( $overview );
		return true;
	}

	/**
	 * Refresh from a job: an error goes to the log and the cache, the job does not fail.
	 *
	 * @return void
	 */
	public static function refresh_quietly() {
		try {
			self::refresh();
		} catch ( KasaException $e ) {
			Events::log( 'billing.refresh_failed', array( 'code' => $e->error_code ) );
			if ( false !== get_option( self::OPTION ) ) {
				$c          = self::get();
				$c['error'] = $e->error_code;
				self::put( $c );
			}
		}
	}

	/**
	 * Invoice text without an exception.
	 *
	 * @param string $id Invoice.
	 * @return string|null
	 */
	public static function text_quietly( $id ) {
		try {
			return Client::invoice_text( $id );
		} catch ( KasaException $e ) {
			return null;
		}
	}

	/**
	 * Without a webhook, the refresh notices the money: if the balance covers the required sum, WAITING_FUNDS receipts go out now.
	 *
	 * @param array<string,mixed> $overview Response of GET /v1/billing.
	 * @return void
	 */
	private static function after_refresh( array $overview ) {
		$funds = Repo::waiting_funds();
		if ( empty( $funds['count'] ) ) {
			return;
		}
		$d        = (array) $funds['details'];
		$required = isset( $d['required'] ) ? Money::to_kop( $d['required'] ) : 1;
		$balance  = Money::to_kop( $overview['balance'] ?? '0' );
		if ( $balance >= max( 1, $required ) ) {
			Queue::wake_waiting_funds();
		}
	}

	/**
	 * Schedule a single refresh (after a receipt, webhook or offer).
	 *
	 * @param int $delay Delay, seconds.
	 * @return void
	 */
	public static function schedule( $delay ) {
		if ( ! function_exists( 'as_schedule_single_action' ) || ! Connection::is_connected() ) {
			return;
		}
		if ( as_has_scheduled_action( self::HOOK . '_once', array(), Options::AS_GROUP ) ) {
			return;
		}
		as_schedule_single_action( time() + max( 0, (int) $delay ), self::HOOK . '_once', array(), Options::AS_GROUP );
	}

	/**
	 * Recurring, every 15 minutes. The queue is checked at most once an hour (transient marker).
	 *
	 * @return void
	 */
	public static function ensure_recurring() {
		if ( ! function_exists( 'as_schedule_recurring_action' ) || ! Connection::is_connected() || get_transient( self::HOOK . '_checked' ) ) {
			return;
		}
		set_transient( self::HOOK . '_checked', 1, HOUR_IN_SECONDS );
		if ( ! as_has_scheduled_action( self::HOOK, array(), Options::AS_GROUP ) ) {
			as_schedule_recurring_action( time() + 60, self::EVERY, self::HOOK, array(), Options::AS_GROUP );
		}
	}

	/**
	 * Delete the cache (site disconnect, plugin removal).
	 *
	 * @return void
	 */
	public static function forget() {
		delete_option( self::OPTION );
		delete_transient( self::HOOK . '_checked' );
		delete_transient( Invoices::LAST );
		self::forget_qr();
	}

	/**
	 * Invoice QR codes in transients: by prefix (names by invoice id are not known in advance).
	 *
	 * @return void
	 */
	public static function forget_qr() {
		global $wpdb;
		// Names are queried by prefix; deletion goes through the transients API so that no option cache is left.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- search by prefix, the API cannot do it.
		$names = $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( '_transient_' . Rest::QR_PREFIX ) . '%' ) );
		foreach ( (array) $names as $name ) {
			delete_transient( substr( (string) $name, strlen( '_transient_' ) ) );
		}
	}
}
