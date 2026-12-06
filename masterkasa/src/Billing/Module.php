<?php
/**
 * Billing module: the prepaid MasterKit Kasa balance (payment for fiscal receipts under the Kasa offer).
 *
 * Separated from the core: the `bin/build-zip.sh --without-billing` build has no src/Billing/ directory,
 * the core calls the module only through its own masterkasa_* filters and actions.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Billing;

use MasterKasa\Admin\Page;
use MasterKasa\Connection;
use MasterKasa\Receipts\Money;
use MasterKasa\Receipts\Queue;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the module hooks.
 */
final class Module {

	/** Balance tab. */
	const TAB = 'balance';

	/** Kasa webhook events the module subscribes the site to. */
	const EVENTS = array( 'billing.balance_low', 'billing.insufficient_funds', 'billing.payment_recorded' );

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		Tab::init();
		Banners::init();
		Rest::init();
		add_filter( 'masterkasa_tabs', array( __CLASS__, 'tabs' ) );
		add_filter( 'masterkasa_webhook_events', array( __CLASS__, 'webhook_events' ) );
		add_action( 'masterkasa_webhook_received', array( __CLASS__, 'on_webhook' ), 10, 2 );
		add_action( 'masterkasa_receipt_issued', array( __CLASS__, 'on_receipt' ) );
		add_action( 'masterkasa_offer_accepted', array( __CLASS__, 'soon' ) );
		add_action( 'masterkasa_connection_reset', array( Cache::class, 'forget' ) );
		add_action( Cache::HOOK, array( Cache::class, 'refresh_quietly' ) );
		add_action( Cache::HOOK . '_once', array( Cache::class, 'refresh_quietly' ) );
		add_action( 'admin_init', array( Cache::class, 'ensure_recurring' ) );
		add_filter( 'masterkasa_overview_kpi', array( __CLASS__, 'overview_kpi' ) );
		add_filter( 'masterkasa_setup_steps', array( __CLASS__, 'setup_steps' ) );
		add_filter( 'masterkasa_setup_step_text', array( __CLASS__, 'step_text' ), 10, 2 );
		add_action( 'masterkasa_setup_step_action', array( __CLASS__, 'step_action' ), 10, 2 );
		add_filter( 'masterkasa_help_sections', array( __CLASS__, 'help' ) );
	}

	/**
	 * Balance tab after Receipts.
	 *
	 * @param array<string,string> $tabs Tabs.
	 * @return array<string,string>
	 */
	public static function tabs( $tabs ) {
		$out = array();
		foreach ( (array) $tabs as $k => $v ) {
			$out[ $k ] = $v;
			if ( 'receipts' === $k ) {
				$out[ self::TAB ] = __( 'Balance', 'masterkasa' );
			}
		}
		if ( ! isset( $out[ self::TAB ] ) ) {
			$out[ self::TAB ] = __( 'Balance', 'masterkasa' );
		}
		return $out;
	}

	/**
	 * Subscribe the webhook to billing.* too.
	 *
	 * @param array<int,string> $events Events.
	 * @return array<int,string>
	 */
	public static function webhook_events( $events ) {
		return array_values( array_unique( array_merge( (array) $events, self::EVENTS ) ) );
	}

	/**
	 * Webhook billing.*: refresh the cache; payment_recorded also sends the waiting receipts at once
	 * (the same receipt_id, so there is no second receipt).
	 *
	 * @param string              $type Event.
	 * @param array<string,mixed> $args Data.
	 * @return void
	 */
	public static function on_webhook( $type, $args ) {
		unset( $args );
		if ( 0 !== strpos( (string) $type, 'billing.' ) || ! Connection::background_allowed() ) {
			return;
		}
		if ( 'billing.payment_recorded' === $type ) {
			Cache::refresh_quietly();
			Queue::wake_waiting_funds();
			return;
		}
		self::soon();
	}

	/**
	 * After a fiscal receipt: refresh in a minute (a series of receipts makes one request).
	 *
	 * @param mixed $row Receipt row.
	 * @return void
	 */
	public static function on_receipt( $row ) {
		if ( is_object( $row ) && 'PRODUCTION' === ( $row->register_env ?? '' ) ) {
			Cache::schedule( Cache::AFTER_RECEIPT );
		}
	}

	/**
	 * Refresh in the background now.
	 *
	 * @return void
	 */
	public static function soon() {
		Cache::schedule( 0 );
	}

	/**
	 * Overview KPIs from the Kasa period instead of local totals.
	 *
	 * @param array<string,mixed> $kpi Core block.
	 * @return array<string,mixed>
	 */
	public static function overview_kpi( $kpi ) {
		$o = Cache::get()['overview'];
		if ( ! is_array( $o ) ) {
			return $kpi;
		}
		$p   = is_array( $o['period'] ?? null ) ? $o['period'] : null;
		$uah = __( 'UAH', 'masterkasa' );
		$end = __( 'The period starts with the first payment or the first fiscal receipt.', 'masterkasa' );
		if ( $p ) {
			$days = max( 0, (int) ceil( ( (int) strtotime( (string) $p['endsAt'] ) - time() ) / DAY_IN_SECONDS ) );
			/* translators: %d: days until the period ends. */
			$end = sprintf( _n( 'in %d day', 'in %d days', $days, 'masterkasa' ), $days );
		}
		/* translators: %s: price of the next receipt. */
		$next         = sprintf( __( 'next receipt costs %s', 'masterkasa' ), (string) ( $o['nextOperationPrice'] ?? '0.00' ) . ' ' . $uah );
		$kpi['note']  = $p ? Tab::when( $p['startsAt'] ) . ' – ' . Tab::when( $p['endsAt'] ) : '';
		$kpi['items'] = array(
			array( __( 'Receipts this period', 'masterkasa' ), $p ? (string) (int) $p['operations'] : '0', $next ),
			array( __( 'Charged this period', 'masterkasa' ), $p ? (string) $p['charged'] : '0.00', $uah ),
			array( __( 'Balance', 'masterkasa' ), (string) ( $o['balance'] ?? '0.00' ), $uah ),
			array( __( 'Period ends', 'masterkasa' ), $p ? Tab::when( $p['endsAt'] ) : '—', $end ),
		);
		$tiers        = isset( $o['plan']['tiers'] ) && is_array( $o['plan']['tiers'] ) ? array_values( $o['plan']['tiers'] ) : array();
		$here         = Ledger::tier_index( ( $p ? (int) $p['operations'] : 0 ) + 1, $tiers );
		$kpi['after'] = '';
		if ( $here >= 0 ) {
			list( $range, $price ) = Tab::tier_label( (array) $tiers[ $here ] );
			/* translators: 1: range of receipts, 2: price. */
			$kpi['after'] = '<p class="masterkasa-tier-now">' . esc_html( sprintf( __( 'Price scale — you are here: %1$s, %2$s.', 'masterkasa' ), $range, $price ) ) . ' <a href="' . esc_url( Page::url( self::TAB ) ) . '">' . esc_html__( 'Open Balance', 'masterkasa' ) . '</a></p>';
		}
		return $kpi;
	}

	/**
	 * Step "Top up the Kasa balance" before the mode: done when the balance is above zero or the ledger has a payment.
	 *
	 * @param array<string,bool> $steps Steps.
	 * @return array<string,bool>
	 */
	public static function setup_steps( $steps ) {
		$c    = Cache::get();
		$done = is_array( $c['overview'] ) && Money::to_kop( $c['overview']['balance'] ?? '0' ) > 0;
		foreach ( (array) $c['ledger'] as $e ) {
			if ( is_array( $e ) && 'payment' === ( $e['type'] ?? '' ) ) {
				$done = true;
			}
		}
		$out = array();
		foreach ( (array) $steps as $id => $ok ) {
			if ( 'mode' === $id ) {
				$out[ self::TAB ] = $done;
			}
			$out[ $id ] = $ok;
		}
		if ( ! isset( $out[ self::TAB ] ) ) {
			$out[ self::TAB ] = $done;
		}
		return $out;
	}

	/**
	 * Step text.
	 *
	 * @param array{0:string,1:string} $text Title and explanation.
	 * @param string                   $id   Step.
	 * @return array{0:string,1:string}
	 */
	public static function step_text( $text, $id ) {
		if ( self::TAB !== $id ) {
			return $text;
		}
		return array( __( 'Top up the Kasa balance', 'masterkasa' ), __( 'Fiscal receipts are paid from the prepaid Kasa balance under its public offer. Create an invoice and pay it from your bank.', 'masterkasa' ) );
	}

	/**
	 * Step button in the wizard.
	 *
	 * @param string $id   Step.
	 * @param bool   $done Done.
	 * @return void
	 */
	public static function step_action( $id, $done ) {
		if ( self::TAB === $id && ! $done ) {
			echo '<a class="button button-primary" href="' . esc_url( Page::url( self::TAB ) ) . '">' . esc_html__( 'Open Balance', 'masterkasa' ) . '</a>';
		}
	}

	/**
	 * Help section about the price and top-ups.
	 *
	 * @param array<string,array<string,mixed>> $sections Sections.
	 * @return array<string,array<string,mixed>>
	 */
	public static function help( $sections ) {
		$sections[ self::TAB ] = array(
			'title' => __( 'Balance and price', 'masterkasa' ),
			'items' => array(
				array(
					'q'     => __( 'How are fiscal receipts paid for?', 'masterkasa' ),
					'k'     => 'balance price tier invoice top up',
					'a'     => __( 'From the prepaid balance of MasterKit Kasa under its public offer: each sale or return on a fiscal register is charged by the price scale of the period. The test register is free; the plugin itself is free.', 'masterkasa' ),
					'links' => array( array( __( 'Open Balance', 'masterkasa' ), self::TAB ) ),
					'offer' => true,
				),
				array(
					'q'     => __( 'How do I top up the balance?', 'masterkasa' ),
					'k'     => 'invoice top up qr bank',
					'a'     => __( 'Balance tab → Create invoice. Pay it by the details or the QR code in your banking app. The money arrives on the balance after Kasa records the payment; receipts that waited for it go out by themselves.', 'masterkasa' ),
					'links' => array( array( __( 'Open Balance', 'masterkasa' ), self::TAB ) ),
				),
			),
		);
		return $sections;
	}
}

add_action( 'masterkasa_modules_init', array( Module::class, 'init' ) );
