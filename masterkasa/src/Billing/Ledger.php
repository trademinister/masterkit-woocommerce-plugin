<?php
/**
 * Kasa balance ledger and calculations on it without calling Kasa: cursor, tiers, forecast.
 *
 * Kasa returns the ledger from oldest to newest (seq > cursor ORDER BY seq): the plugin keeps its own
 * cursor and reads only new entries, the last N come from its own copy.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Billing;

use MasterKasa\Receipts\Money;

defined( 'ABSPATH' ) || exit;

/**
 * Pure functions of the ledger and the price plan (covered by unit tests).
 */
final class Ledger {

	/** How many latest ledger entries the cache keeps. */
	const KEEP = 100;

	/** How many ledger pages to read per refresh (500 entries each). */
	const MAX_PAGES = 20;

	/**
	 * Add new entries to the local copy: no duplicates by seq, ascending, the last KEEP.
	 *
	 * @param array<int,mixed> $kept    Local copy.
	 * @param array<int,mixed> $entries New entries of the page.
	 * @return array{entries:array<int,array<string,mixed>>,cursor:string|null}
	 */
	public static function merge( array $kept, array $entries ) {
		$by = array();
		foreach ( array_merge( $kept, $entries ) as $e ) {
			if ( is_array( $e ) && isset( $e['seq'] ) && 1 === preg_match( '/^\d+$/', (string) $e['seq'] ) ) {
				$by[ (string) $e['seq'] ] = $e;
			}
		}
		uksort(
			$by,
			static function ( $a, $b ) {
				return strlen( $a ) === strlen( $b ) ? strcmp( $a, $b ) : strlen( $a ) - strlen( $b );
			}
		);
		$all  = array_values( $by );
		$last = $all ? (string) $all[ count( $all ) - 1 ]['seq'] : null;
		return array(
			'entries' => array_slice( $all, -self::KEEP ),
			'cursor'  => $last,
		);
	}

	/**
	 * Read the ledger from the cursor to the end.
	 *
	 * @param array<int,array<string,mixed>> $kept   Local copy.
	 * @param string|null                    $cursor Local cursor.
	 * @param callable                       $fetch  function( ?string $cursor ): array{entries, nextCursor}.
	 * @return array{entries:array<int,array<string,mixed>>,cursor:string|null}
	 */
	public static function sync( array $kept, $cursor, callable $fetch ) {
		$out = array(
			'entries' => $kept,
			'cursor'  => $cursor,
		);
		for ( $i = 0; $i < self::MAX_PAGES; $i++ ) {
			$page    = (array) $fetch( $out['cursor'] );
			$entries = isset( $page['entries'] ) && is_array( $page['entries'] ) ? $page['entries'] : array();
			$merged  = self::merge( $out['entries'], $entries );
			$out     = array(
				'entries' => $merged['entries'],
				'cursor'  => null !== $merged['cursor'] ? $merged['cursor'] : $out['cursor'],
			);
			if ( empty( $page['nextCursor'] ) || ! $entries ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Tier for operation number count: n = max(1, count),
	 * the tier where from ≤ n ≤ upTo, otherwise the last one.
	 *
	 * @param int                            $count Operation number.
	 * @param array<int,array<string,mixed>> $tiers Kasa tiers { from, upTo, unitPrice, blockPrice }.
	 * @return int Index, or -1 without tiers.
	 */
	public static function tier_index( $count, array $tiers ) {
		if ( ! $tiers ) {
			return -1;
		}
		$n = max( 1, (int) $count );
		foreach ( array_values( $tiers ) as $i => $t ) {
			$from = (int) ( $t['from'] ?? 1 );
			$to   = isset( $t['upTo'] ) ? (int) $t['upTo'] : PHP_INT_MAX;
			if ( $n >= $from && $n <= $to ) {
				return $i;
			}
		}
		return count( $tiers ) - 1;
	}

	/**
	 * Kind of the tier price: per (per receipt), block (once for the range), free (included).
	 *
	 * @param array<string,mixed> $tier Tier.
	 * @return array{0:string,1:string} Kind and price "1.00".
	 */
	public static function tier_kind( array $tier ) {
		if ( isset( $tier['blockPrice'] ) ) {
			return Money::to_kop( $tier['blockPrice'] ) > 0 ? array( 'block', Money::fmt2( Money::to_kop( $tier['blockPrice'] ) ) ) : array( 'free', '0.00' );
		}
		$unit = isset( $tier['unitPrice'] ) ? Money::to_kop( $tier['unitPrice'] ) : 0;
		return $unit > 0 ? array( 'per', Money::fmt2( $unit ) ) : array( 'free', '0.00' );
	}

	/**
	 * Forecast "lasts about N days": charge entries of the last 30 days
	 * divided by the number of days since the first of them. No charges or no balance: null.
	 *
	 * @param array<int,mixed> $entries     Ledger.
	 * @param int              $balance_kop Balance, kopecks.
	 * @param int              $now         Unix time.
	 * @return int|null Days.
	 */
	public static function days_left( array $entries, $balance_kop, $now ) {
		$since = $now - 30 * DAY_IN_SECONDS;
		$spent = 0;
		$first = null;
		foreach ( $entries as $e ) {
			if ( ! is_array( $e ) || 'charge' !== ( $e['type'] ?? '' ) ) {
				continue;
			}
			$at = strtotime( (string) ( $e['createdAt'] ?? '' ) );
			if ( false === $at || $at < $since || $at > $now ) {
				continue;
			}
			$spent += abs( Money::to_kop( $e['amount'] ?? '0' ) );
			$first  = null === $first ? $at : min( $first, $at );
		}
		if ( $spent <= 0 || null === $first || $balance_kop <= 0 ) {
			return null;
		}
		$days = max( 1, (int) ceil( ( $now - $first ) / DAY_IN_SECONDS ) );
		return (int) floor( $balance_kop * $days / $spent );
	}
}
