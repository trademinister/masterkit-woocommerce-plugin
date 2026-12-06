<?php
/**
 * Receipt log periods in the site time zone, not the server's: "today" at 02:00 Kyiv time is
 * still yesterday in UTC. The end of a period is the start of the NEXT day.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Period.
 */
final class Period {

	/**
	 * Calendar date in the time zone as Y-m-d.
	 *
	 * @param int           $ts Timestamp.
	 * @param \DateTimeZone $tz Time zone.
	 * @return string
	 */
	public static function local_day( $ts, \DateTimeZone $tz ) {
		return ( new \DateTimeImmutable( '@' . (int) $ts ) )->setTimezone( $tz )->format( 'Y-m-d' );
	}

	/**
	 * Start of the day (00:00 in the time zone) as a UTC timestamp.
	 *
	 * @param string        $day Y-m-d.
	 * @param \DateTimeZone $tz  Time zone.
	 * @return int
	 */
	public static function start_of_day( $day, \DateTimeZone $tz ) {
		return ( new \DateTimeImmutable( $day . ' 00:00:00', $tz ) )->getTimestamp();
	}

	/**
	 * Date plus days.
	 *
	 * @param string $day  Y-m-d.
	 * @param int    $days Days.
	 * @return string
	 */
	public static function add_days( $day, $days ) {
		return ( new \DateTimeImmutable( $day . ' 12:00:00', new \DateTimeZone( 'UTC' ) ) )->modify( ( $days >= 0 ? '+' : '' ) . (int) $days . ' days' )->format( 'Y-m-d' );
	}

	/**
	 * Monday of the week the date belongs to.
	 *
	 * @param string $day Y-m-d.
	 * @return string
	 */
	public static function start_of_week_day( $day ) {
		$n = (int) ( new \DateTimeImmutable( $day . ' 12:00:00', new \DateTimeZone( 'UTC' ) ) )->format( 'N' );
		return self::add_days( $day, 1 - $n );
	}

	/**
	 * Filter bounds. An unknown kind means today.
	 *
	 * @param string|null   $kind today | week | all | custom.
	 * @param string|null   $from Y-m-d.
	 * @param string|null   $to   Y-m-d (inclusive).
	 * @param \DateTimeZone $tz   Site time zone.
	 * @param int|null      $now  Current time.
	 * @return array{kind:string,from:string|null,to:string|null,start:int|null,end:int|null}
	 */
	public static function resolve( $kind, $from, $to, \DateTimeZone $tz, $now = null ) {
		$kind   = in_array( $kind, array( 'week', 'custom', 'all' ), true ) ? $kind : 'today';
		$today  = self::local_day( null === $now ? time() : (int) $now, $tz );
		$is_day = static function ( $v ) {
			return is_string( $v ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $v );
		};
		if ( 'all' === $kind ) {
			return array(
				'kind'  => $kind,
				'from'  => null,
				'to'    => null,
				'start' => null,
				'end'   => null,
			);
		}
		if ( 'custom' === $kind ) {
			$f = $is_day( $from ) ? $from : $today;
			$t = $is_day( $to ) && $to >= $f ? $to : $f;
			return array(
				'kind'  => $kind,
				'from'  => $f,
				'to'    => $t,
				'start' => self::start_of_day( $f, $tz ),
				'end'   => self::start_of_day( self::add_days( $t, 1 ), $tz ),
			);
		}
		$f = 'week' === $kind ? self::start_of_week_day( $today ) : $today;
		return array(
			'kind'  => $kind,
			'from'  => $f,
			'to'    => $today,
			'start' => self::start_of_day( $f, $tz ),
			'end'   => self::start_of_day( self::add_days( $today, 1 ), $tz ),
		);
	}

	/**
	 * "Today, 14:58" / "Yesterday, 09:10" / date and time in the site format.
	 *
	 * @param string|null $utc Database date (UTC).
	 * @return string
	 */
	public static function day_time( $utc ) {
		if ( ! $utc ) {
			return '—';
		}
		$ts    = (int) strtotime( $utc . ' UTC' );
		$tz    = wp_timezone();
		$day   = self::local_day( $ts, $tz );
		$today = self::local_day( time(), $tz );
		$time  = wp_date( (string) get_option( 'time_format' ), $ts );
		if ( $day === $today ) {
			/* translators: %s: time. */
			return sprintf( __( 'Today, %s', 'masterkasa' ), $time );
		}
		if ( self::add_days( $day, 1 ) === $today ) {
			/* translators: %s: time. */
			return sprintf( __( 'Yesterday, %s', 'masterkasa' ), $time );
		}
		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts );
	}
}
