<?php
/**
 * Order not in hryvnia → hryvnia at the official NBU rate on the settlement date.
 *
 * Conversion is the "fx_nbu" setting (off by default: no requests to the NBU). The total is computed as in
 * Mapper::build_items, with tax on top and fees, otherwise such an order would fail with TOTAL_MISMATCH. The
 * rate is read from the response text, without float. A refund is converted at the rate of the sale receipt.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Receipts;

use MasterKasa\Events;
use MasterKasa\Install\Schema;
use MasterKasa\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * NBU rate.
 */
final class Fx {

	/** NBU open data; for tests, the MASTERKASA_NBU_URL constant. */
	const NBU_URL = 'https://bank.gov.ua/NBUStatService/v1/statdirectory/exchange';

	/** Request timeout, seconds. */
	const TIMEOUT = 15;

	/** A rate is an integer number of millionths: 44.6648 → 44664800. */
	const SCALE = 1000000;

	/** Retry of an order action without a rate: delays, seconds; then the last one repeats until the limit is reached. */
	const RETRY_DELAYS = array( 300, 900, 3600 );

	/** How many times to retry (about two days at an hourly interval). */
	const RETRY_MAX = 48;

	/**
	 * Whether conversion is enabled.
	 *
	 * @return bool
	 */
	public static function enabled() {
		return true === Settings::get( 'fx_nbu' );
	}

	/**
	 * Currency a receipt is possible in: hryvnia, or any when conversion is enabled.
	 *
	 * @param string $currency Currency code.
	 * @return bool
	 */
	public static function currency_ok( $currency ) {
		return 'UAH' === strtoupper( (string) $currency ) || self::enabled();
	}

	/**
	 * NBU URL.
	 *
	 * @return string
	 */
	public static function url() {
		return defined( 'MASTERKASA_NBU_URL' ) ? (string) MASTERKASA_NBU_URL : self::NBU_URL;
	}

	/**
	 * Settlement date: the day the receipt is issued in Europe/Kyiv.
	 *
	 * @param int|null $ts Unix time; null means now.
	 * @return string Y-m-d.
	 */
	public static function settlement_date( $ts = null ) {
		$d = new \DateTimeImmutable( '@' . ( null === $ts ? time() : (int) $ts ) );
		return $d->setTimezone( self::kyiv() )->format( 'Y-m-d' );
	}

	/**
	 * Kyiv time zone. "Europe/Kyiv" is in tzdata since 2022b; PHP with an older database (7.4 on many hosts) only
	 * has "Europe/Kiev", which newer databases keep as an alias.
	 *
	 * @return \DateTimeZone
	 */
	private static function kyiv() {
		$known = in_array( 'Europe/Kyiv', \DateTimeZone::listIdentifiers( \DateTimeZone::ALL_WITH_BC ), true );
		return new \DateTimeZone( $known ? 'Europe/Kyiv' : 'Europe/Kiev' );
	}

	/**
	 * Rate string → millionths, without float: "49.5717" → 49571700. More than six decimals are rounded
	 * half-up.
	 *
	 * @param string $s Rate.
	 * @return int|null Null if not a number or not greater than zero.
	 */
	public static function parse_rate( $s ) {
		if ( 1 !== preg_match( '/^(\d{1,9})(?:\.(\d+))?$/', $s, $m ) ) {
			return null;
		}
		$frac = isset( $m[2] ) ? $m[2] : '';
		$six  = (int) str_pad( substr( $frac, 0, 6 ), 6, '0' );
		if ( strlen( $frac ) > 6 && (int) $frac[6] >= 5 ) {
			++$six;
		}
		$micro = (int) $m[1] * self::SCALE + $six;
		return $micro > 0 ? $micro : null;
	}

	/**
	 * NBU response → currency rate: the row with cc === CODE and rate > 0. Not a JSON array (an error page)
	 * gives null. The rate number is taken from the response text: json_decode would turn it into a float.
	 *
	 * @param string $body Body.
	 * @param string $code Currency.
	 * @return int|null
	 */
	public static function parse_response( $body, $code ) {
		$body = trim( (string) $body );
		if ( '' === $body || '[' !== $body[0] || ! is_array( json_decode( $body, true ) ) ) {
			return null;
		}
		preg_match_all( '/\{[^{}]*\}/', $body, $objects );
		foreach ( $objects[0] as $raw ) {
			$row = json_decode( $raw, true );
			if ( ! is_array( $row ) || ! isset( $row['cc'] ) || strtoupper( (string) $row['cc'] ) !== $code ) {
				continue;
			}
			if ( 1 !== preg_match( '/"rate"\s*:\s*"?([0-9]+(?:\.[0-9]+)?)"?\s*[,}]/', $raw, $m ) ) {
				return null;
			}
			return self::parse_rate( $m[1] );
		}
		return null;
	}

	/**
	 * Rate on a date: from the nbu_rates table, otherwise one request to the NBU and a stored row.
	 *
	 * @param string        $currency Currency.
	 * @param string        $date     Date Y-m-d.
	 * @param callable|null $fetch    For tests: fn(string $url): array{code:int,body:string}|\WP_Error.
	 * @return int Millionths.
	 * @throws FxError There is no rate.
	 */
	public static function rate( $currency, $date, $fetch = null ) {
		global $wpdb;
		$code = strtoupper( (string) $currency );
		if ( 1 !== preg_match( '/^[A-Z]{3}$/', $code ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $date ) ) {
			throw new FxError( esc_html( $code ), esc_html( (string) $date ), esc_html( 'Invalid currency or date' ) );
		}
		$table  = Schema::table_name( $wpdb->prefix, 'nbu_rates' );
		$cached = $wpdb->get_var( $wpdb->prepare( 'SELECT rate_micro FROM %i WHERE currency = %s AND rate_date = %s', $table, $code, $date ) );
		if ( null !== $cached && (int) $cached > 0 ) {
			return (int) $cached;
		}

		// Request format: …?valcode=EUR&date=YYYYMMDD&json.
		$base = self::url();
		$url  = $base . ( false === strpos( $base, '?' ) ? '?' : '&' ) . 'valcode=' . rawurlencode( $code ) . '&date=' . str_replace( '-', '', (string) $date ) . '&json';
		$res  = $fetch ? call_user_func( $fetch, $url ) : self::get( $url );
		if ( is_wp_error( $res ) ) {
			throw new FxError( esc_html( $code ), esc_html( (string) $date ), esc_html( 'NBU rate unavailable: ' . $res->get_error_code() ) );
		}
		if ( 200 !== (int) $res['code'] ) {
			throw new FxError( esc_html( $code ), esc_html( (string) $date ), esc_html( 'NBU answered ' . (int) $res['code'] ) );
		}
		$micro = self::parse_response( (string) $res['body'], $code );
		if ( null === $micro ) {
			// For a future date or an unknown currency the NBU returns an empty array, not an error.
			throw new FxError( esc_html( $code ), esc_html( (string) $date ), esc_html( 'NBU has no ' . $code . ' rate for ' . $date ) );
		}
		// A parallel receipt may have stored the same rate: the UNIQUE duplicate is ignored.
		$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (currency, rate_date, rate_micro, source, created_at) VALUES (%s, %s, %d, %s, %s)', $table, $code, $date, $micro, 'nbu', gmdate( 'Y-m-d H:i:s' ) ) );
		Events::log(
			'fx.rate',
			array(
				'currency' => $code,
				'date'     => (string) $date,
				'rate'     => self::format_rate( $micro ),
			)
		);
		return $micro;
	}

	/**
	 * GET to the NBU: no redirects, 15 s.
	 *
	 * @param string $url URL.
	 * @return array{code:int,body:string}|\WP_Error
	 */
	private static function get( $url ) {
		// The URL is fixed (a constant), not user input: wp_safe_remote_get is not needed and would block the mock.
		$res = wp_remote_get(
			$url,
			array(
				'timeout'     => self::TIMEOUT,
				'redirection' => 0,
				'user-agent'  => 'MasterKasa/' . ( defined( 'MASTERKASA_VERSION' ) ? MASTERKASA_VERSION : '' ) . '; WordPress',
				'headers'     => array( 'Accept' => 'application/json' ),
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return array(
			'code' => (int) wp_remote_retrieve_response_code( $res ),
			'body' => (string) wp_remote_retrieve_body( $res ),
		);
	}

	/**
	 * Currency kopiikas → hryvnia kopiikas, half-up, symmetric for negative values. Integers only: the rate is
	 * split into whole and fractional parts so that the product does not exceed int64.
	 *
	 * @param int $kop   Kopiikas of the currency.
	 * @param int $micro Rate, millionths.
	 * @return int
	 */
	public static function to_uah( $kop, $micro ) {
		$abs   = abs( (int) $kop );
		$whole = $abs * intdiv( (int) $micro, self::SCALE );
		$frac  = $abs * ( (int) $micro % self::SCALE );
		$uah   = $whole + intdiv( $frac + intdiv( self::SCALE, 2 ), self::SCALE );
		return (int) $kop < 0 ? -$uah : $uah;
	}

	/**
	 * Rate for display: 49571700 → "49.5717".
	 *
	 * @param int $micro Millionths.
	 * @return string
	 */
	public static function format_rate( $micro ) {
		$frac = rtrim( str_pad( (string) ( (int) $micro % self::SCALE ), 6, '0', STR_PAD_LEFT ), '0' );
		return intdiv( (int) $micro, self::SCALE ) . ( '' !== $frac ? '.' . str_pad( $frac, 4, '0' ) : '.0000' );
	}

	/**
	 * Snapshot in hryvnia: lines per unit, and the total from the already converted lines in the same way
	 * Mapper::build_items computes it (tax on top, fees, shipping), otherwise the receipt would not add up.
	 *
	 * @param array<string,mixed> $s     Snapshot from OrderSnapshot::from.
	 * @param int                 $micro Rate.
	 * @param string              $date  Settlement date.
	 * @return array<string,mixed>
	 */
	public static function convert_snapshot( array $s, $micro, $date ) {
		$out          = $s;
		$out['lines'] = array();
		foreach ( (array) $s['lines'] as $line ) {
			$line['unit_kop']     = self::to_uah( (int) $line['unit_kop'], $micro );
			$line['discount_kop'] = self::to_uah( (int) $line['discount_kop'], $micro );
			$line['tax_kop']      = self::to_uah( (int) $line['tax_kop'], $micro );
			$out['lines'][]       = $line;
		}
		foreach ( array( 'shipping', 'fees' ) as $group ) {
			$out[ $group ] = array();
			foreach ( isset( $s[ $group ] ) ? (array) $s[ $group ] : array() as $row ) {
				$row['price_kop'] = self::to_uah( (int) $row['price_kop'], $micro );
				$row['tax_kop']   = self::to_uah( (int) $row['tax_kop'], $micro );
				$out[ $group ][]  = $row;
			}
		}
		$out['currency']  = 'UAH';
		$out['total_kop'] = self::total_of( $out );
		if ( isset( $out['transaction'] ) && is_array( $out['transaction'] ) ) {
			$out['transaction']['amount_kop'] = $out['total_kop'];
		}
		$out['fx'] = array(
			'currency'         => strtoupper( (string) $s['currency'] ),
			'date'             => (string) $date,
			'rate_micro'       => (int) $micro,
			'source_total_kop' => (int) $s['total_kop'],
		);
		return $out;
	}

	/**
	 * Snapshot total by the rules of Mapper::build_items: a product is price × quantity − discount + tax on top
	 * (lines with a total ≤ 0 are not in the receipt), a fee is its price with tax on top (a negative fee
	 * reduces the total), shipping counts when its total > 0.
	 *
	 * @param array<string,mixed> $s Snapshot.
	 * @return int
	 */
	public static function total_of( array $s ) {
		$included = ! empty( $s['taxes_included'] );
		$total    = 0;
		foreach ( (array) $s['lines'] as $line ) {
			$qty = (int) $line['quantity'];
			if ( $qty <= 0 ) {
				continue;
			}
			$top   = ! $included && (int) $line['tax_kop'] > 0 ? (int) $line['tax_kop'] : 0;
			$final = (int) $line['unit_kop'] * $qty - (int) $line['discount_kop'] + $top;
			if ( $final > 0 ) {
				$total += $final;
			}
		}
		foreach ( isset( $s['fees'] ) ? (array) $s['fees'] : array() as $fee ) {
			$total += (int) $fee['price_kop'] + ( $included ? 0 : (int) $fee['tax_kop'] );
		}
		foreach ( isset( $s['shipping'] ) ? (array) $s['shipping'] : array() as $ship ) {
			$price = (int) $ship['price_kop'] + ( ! $included && (int) $ship['tax_kop'] > 0 ? (int) $ship['tax_kop'] : 0 );
			if ( $price > 0 ) {
				$total += $price;
			}
		}
		return $total;
	}

	/**
	 * Refund of an order in a foreign currency, at the rate of the sale receipt: a refund of the whole order
	 * amount equals the hryvnia total of the sale, a partial one is converted at the same rate.
	 *
	 * @param array<string,mixed> $input OrderSnapshot::refund.
	 * @param array<string,mixed> $fx    The payload['fx'] of the sale receipt.
	 * @param int                 $sale_total_kop Sale total, hryvnia.
	 * @return array<string,mixed>
	 */
	public static function convert_refund( array $input, array $fx, $sale_total_kop ) {
		$micro                 = (int) $fx['rate_micro'];
		$input['amount_kop']   = (int) $input['amount_kop'] === (int) $fx['source_total_kop'] ? (int) $sale_total_kop : self::to_uah( (int) $input['amount_kop'], $micro );
		$input['shipping_kop'] = self::to_uah( (int) $input['shipping_kop'], $micro );
		return $input;
	}

	/**
	 * Order action without a rate: retried with a growing delay; after the limit, a log entry.
	 *
	 * @param int    $order_id Order.
	 * @param string $topic    Topic.
	 * @return bool Whether a retry was scheduled.
	 */
	public static function retry_later( $order_id, $topic ) {
		$key   = 'masterkasa_fx_try_' . (int) $order_id;
		$tries = (int) get_transient( $key );
		if ( $tries >= self::RETRY_MAX ) {
			delete_transient( $key );
			Events::log(
				'fx.gave_up',
				array(
					'orderId' => (int) $order_id,
					'tries'   => $tries,
				)
			);
			return false;
		}
		set_transient( $key, $tries + 1, 3 * DAY_IN_SECONDS );
		$delays = self::RETRY_DELAYS;
		Queue::defer_order( (int) $order_id, (string) $topic, $delays[ min( $tries, count( $delays ) - 1 ) ] );
		return true;
	}

	/**
	 * The rate was found: the order's retry counter is reset.
	 *
	 * @param int $order_id Order.
	 * @return void
	 */
	public static function retry_done( $order_id ) {
		delete_transient( 'masterkasa_fx_try_' . (int) $order_id );
	}
}
