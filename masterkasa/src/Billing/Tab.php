<?php
/**
 * Balance tab.
 * The screen reads only the cache; Kasa is called by the Refresh and Create invoice buttons and the threshold form.
 *
 * @package MasterKasa
 */

namespace MasterKasa\Billing;

use MasterKasa\Admin\Actions;
use MasterKasa\Admin\Messages;
use MasterKasa\Admin\Page;
use MasterKasa\Connection;
use MasterKasa\Kasa\KasaException;
use MasterKasa\Receipts\Money;

defined( 'ABSPATH' ) || exit;

/**
 * The screen and its actions.
 */
final class Tab {

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'masterkasa_render_tab_' . Module::TAB, array( __CLASS__, 'render' ) );
		add_action( 'admin_post_masterkasa_billing_refresh', array( __CLASS__, 'refresh' ) );
		add_action( 'admin_post_masterkasa_billing_invoice', array( __CLASS__, 'invoice' ) );
		add_action( 'admin_post_masterkasa_billing_text', array( __CLASS__, 'text' ) );
		add_action( 'admin_post_masterkasa_billing_threshold', array( __CLASS__, 'threshold' ) );
	}

	/**
	 * ISO date from Kasa in the site time zone.
	 *
	 * @param mixed $iso Date.
	 * @param bool  $time With time.
	 * @return string
	 */
	public static function when( $iso, $time = false ) {
		$ts = is_string( $iso ) && '' !== $iso ? strtotime( $iso ) : false;
		if ( ! $ts ) {
			return '—';
		}
		return (string) wp_date( get_option( 'date_format' ) . ( $time ? ' ' . get_option( 'time_format' ) : '' ), $ts );
	}

	/**
	 * Tier label: range and price.
	 *
	 * @param array<string,mixed> $tier Tier.
	 * @return array{0:string,1:string}
	 */
	public static function tier_label( array $tier ) {
		$from  = (int) ( $tier['from'] ?? 1 );
		$range = isset( $tier['upTo'] )
			/* translators: 1: first receipt of the range, 2: last receipt of the range. */
			? sprintf( __( '%1$s–%2$s', 'masterkasa' ), number_format_i18n( $from ), number_format_i18n( (int) $tier['upTo'] ) )
			/* translators: %s: first receipt of the open range. */
			: sprintf( __( '%s+', 'masterkasa' ), number_format_i18n( $from ) );
		list( $kind, $price ) = Ledger::tier_kind( $tier );
		if ( 'free' === $kind ) {
			return array( $range, __( 'included', 'masterkasa' ) );
		}
		$money = $price . ' ' . __( 'UAH', 'masterkasa' );
		return array(
			$range,
			'block' === $kind
				/* translators: %s: price of the whole range. */
				? sprintf( __( '%s once, covers the range', 'masterkasa' ), $money )
				/* translators: %s: price per receipt. */
				: sprintf( __( '%s per receipt', 'masterkasa' ), $money ),
		);
	}

	/**
	 * Label of a ledger entry.
	 *
	 * @param array<string,mixed> $e Entry.
	 * @return string
	 */
	public static function entry_label( array $e ) {
		$ops = array(
			'sale'   => __( 'sale', 'masterkasa' ),
			'return' => __( 'return', 'masterkasa' ),
			'storno' => __( 'cancellation', 'masterkasa' ),
		);
		$op  = isset( $e['operationType'], $ops[ $e['operationType'] ] ) ? $ops[ $e['operationType'] ] : '';
		switch ( $e['type'] ?? '' ) {
			case 'payment':
				return __( 'Top-up', 'masterkasa' );
			case 'charge':
				/* translators: 1: operation (sale, return), 2: number of the operation in the period. */
				return '' !== $op ? sprintf( __( 'Charge: %1$s, operation %2$d of the period', 'masterkasa' ), $op, (int) ( $e['ordinal'] ?? 0 ) ) : __( 'Charge', 'masterkasa' );
			case 'refund':
				return __( 'Refund for an operation without a receipt', 'masterkasa' );
			case 'payout':
				return __( 'Payout of the balance', 'masterkasa' );
		}
		return (string) ( $e['type'] ?? '' );
	}

	/**
	 * Error text for an invoice or the threshold.
	 *
	 * @param KasaException $e Error.
	 * @return string
	 */
	public static function error_text( KasaException $e ) {
		switch ( $e->error_code ) {
			case 'BILLING_ISSUER_UNCONFIRMED':
			case 'BILLING_ISSUER_MISSING':
			case 'BILLING_ISSUER_INCOMPLETE':
				return __( 'Invoices are temporarily unavailable: Kasa has not confirmed the payee details yet. Try again later.', 'masterkasa' );
			case 'OFFER_ACCEPT_REQUIRED':
				return __( 'Kasa issues invoices only after the new version of the public offer is accepted. Accept it on the Overview or Connection tab.', 'masterkasa' );
			case 'INVOICE_NOT_APPLICABLE':
				return __( 'Kasa does not issue prepayment invoices for this organization.', 'masterkasa' );
			case 'INVOICE_QR_UNAVAILABLE':
				return __( 'The payment QR code is unavailable for this invoice. Pay by the details above.', 'masterkasa' );
			case 'VALIDATION_ERROR':
				return __( 'Check the amount: a number greater than zero with up to two decimals, at most 100000.00 for the threshold.', 'masterkasa' );
			case 'BILLING_INVOICE_BUSY':
				return __( 'The invoice is already being created. Wait a few seconds and refresh the page.', 'masterkasa' );
		}
		return Messages::for_exception( $e );
	}

	/**
	 * Screen.
	 *
	 * @return void
	 */
	public static function render() {
		echo '<h2>' . esc_html__( 'Kasa balance', 'masterkasa' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'You pay only for fiscal receipts — sales and returns on a fiscal register. The test register is free.', 'masterkasa' ) . ' ' . esc_html__( 'Receipts are paid from the prepaid balance of MasterKit Kasa under its public offer; the plugin itself is free.', 'masterkasa' ) . ' <a href="' . esc_url( Page::OFFER_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Public offer of MasterKasa', 'masterkasa' ) . '</a></p>';
		if ( ! Connection::is_connected() ) {
			echo '<p>' . esc_html__( 'Connect the site to Kasa to see the balance.', 'masterkasa' ) . '</p>';
			return;
		}
		$c = Cache::get();
		$o = is_array( $c['overview'] ) ? $c['overview'] : null;
		echo '<p class="description">';
		if ( $c['fetched_at'] ) {
			/* translators: %s: date and time. */
			echo esc_html( sprintf( __( 'Updated from Kasa: %s', 'masterkasa' ), self::when( $c['fetched_at'], true ) ) ) . ' ';
		}
		echo '</p>';
		Page::button( 'masterkasa_billing_refresh', __( 'Refresh', 'masterkasa' ), 'secondary' );
		if ( $c['error'] ) {
			/* translators: %s: error code from Kasa. */
			echo '<div class="notice notice-warning inline"><p>' . esc_html( sprintf( __( 'The last update from Kasa failed (%s). The data below may be out of date.', 'masterkasa' ), (string) $c['error'] ) ) . '</p></div>';
		}
		if ( null === $o ) {
			echo '<p>' . esc_html__( 'The balance has not been loaded from Kasa yet. Click “Refresh”.', 'masterkasa' ) . '</p>';
			return;
		}
		self::render_kpis( $o, $c );
		self::render_tiers( $o );
		self::render_invoices( $o, $c );
		self::render_ledger( $c );
		self::render_periods( $c );
		self::render_threshold( $o );
	}

	/**
	 * Balance, period, price of the next receipt, forecast.
	 *
	 * @param array<string,mixed> $o Response of GET /v1/billing.
	 * @param array<string,mixed> $c Cache.
	 * @return void
	 */
	private static function render_kpis( array $o, array $c ) {
		$p     = is_array( $o['period'] ?? null ) ? $o['period'] : null;
		$uah   = __( 'UAH', 'masterkasa' );
		$items = array(
			array( __( 'Balance', 'masterkasa' ), (string) ( $o['balance'] ?? '0.00' ), $uah, 'balance' ),
			/* translators: %s: currency. */
			array( __( 'Next receipt', 'masterkasa' ), (string) ( $o['nextOperationPrice'] ?? '0.00' ), $uah, 'next' ),
			array( __( 'Receipts this period', 'masterkasa' ), $p ? (string) (int) $p['operations'] : '0', $p ? self::when( $p['startsAt'] ) . ' – ' . self::when( $p['endsAt'] ) : '', 'operations' ),
			array( __( 'Charged this period', 'masterkasa' ), $p ? (string) $p['charged'] : '0.00', $uah, 'charged' ),
		);
		echo '<div class="masterkasa-kpis">';
		foreach ( $items as $k ) {
			echo '<div class="masterkasa-kpi masterkasa-box" data-kpi="' . esc_attr( $k[3] ) . '"><p class="description">' . esc_html( $k[0] ) . '</p><p class="masterkasa-kpi-value">' . esc_html( $k[1] ) . '</p><p class="description">' . esc_html( $k[2] ) . '</p></div>';
		}
		echo '</div>';
		if ( $p ) {
			/* translators: %s: date. */
			echo '<p>' . esc_html( sprintf( __( 'The period ends on %s.', 'masterkasa' ), self::when( $p['endsAt'] ) ) ) . '</p>';
		} else {
			echo '<p class="masterkasa-no-period">' . esc_html__( 'The period starts with the first payment or the first fiscal receipt.', 'masterkasa' ) . '</p>';
		}
		$days = Ledger::days_left( (array) $c['ledger'], Money::to_kop( $o['balance'] ?? '0' ), time() );
		if ( null !== $days ) {
			/* translators: %d: days. */
			echo '<p class="masterkasa-forecast">' . esc_html( sprintf( _n( 'At the pace of the last 30 days the balance lasts about %d day.', 'At the pace of the last 30 days the balance lasts about %d days.', $days, 'masterkasa' ), $days ) ) . '</p>';
		}
	}

	/**
	 * Price scale with "You are here".
	 *
	 * @param array<string,mixed> $o Response of GET /v1/billing.
	 * @return void
	 */
	private static function render_tiers( array $o ) {
		$tiers = isset( $o['plan']['tiers'] ) && is_array( $o['plan']['tiers'] ) ? array_values( $o['plan']['tiers'] ) : array();
		if ( ! $tiers ) {
			return;
		}
		$ops  = isset( $o['period']['operations'] ) ? (int) $o['period']['operations'] : 0;
		$here = Ledger::tier_index( $ops + 1, $tiers );
		echo '<h3>' . esc_html__( 'Price scale', 'masterkasa' ) . '</h3><table class="widefat striped masterkasa-tiers"><tbody>';
		foreach ( $tiers as $i => $t ) {
			list( $range, $price ) = self::tier_label( (array) $t );
			echo '<tr' . ( $i === $here ? ' class="masterkasa-tier-here"' : '' ) . '><td>' . esc_html( $range ) . '</td><td>' . esc_html( $price ) . '</td><td>' . ( $i === $here ? '<span class="masterkasa-chip masterkasa-badge-success">' . esc_html__( 'You are here', 'masterkasa' ) . '</span>' : '' ) . '</td></tr>';
		}
		echo '</tbody></table>';
		if ( ! empty( $o['plan']['pricesIncludeVat'] ) ) {
			echo '<p class="description">' . esc_html__( 'Prices include VAT.', 'masterkasa' ) . '</p>';
		}
	}

	/**
	 * Invoices: form, list, payment details and QR of the selected one.
	 *
	 * @param array<string,mixed> $o Response of GET /v1/billing.
	 * @param array<string,mixed> $c Cache.
	 * @return void
	 */
	private static function render_invoices( array $o, array $c ) {
		echo '<h3>' . esc_html__( 'Invoices', 'masterkasa' ) . '</h3>';
		if ( ! empty( $o['offer']['restricted'] ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'Top-ups and new registers are unavailable until the offer is accepted.', 'masterkasa' ) . '</p></div>';
		} else {
			echo '<p class="description">' . esc_html__( 'Kasa issues an invoice with the payee details; pay it from your bank. The money arrives on the balance after Kasa records the payment.', 'masterkasa' ) . '</p>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="masterkasa-invoice-form masterkasa-filters"><input type="hidden" name="action" value="masterkasa_billing_invoice">';
			wp_nonce_field( 'masterkasa_billing_invoice' );
			echo '<label>' . esc_html__( 'Amount, UAH', 'masterkasa' ) . '<input type="text" class="masterkasa-amount" inputmode="decimal" name="amount" value="500.00" required pattern="[0-9 ]{1,16}([.,][0-9]{1,2})?"></label>';
			echo '<input type="submit" class="button button-primary" data-masterkasa-once value="' . esc_attr__( 'Create invoice', 'masterkasa' ) . '"></form>';
		}
		$invoices = (array) $c['invoices'];
		if ( ! $invoices ) {
			echo '<p>' . esc_html__( 'No invoices yet.', 'masterkasa' ) . '</p>';
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- selects the invoice to show, read only.
		$sel   = isset( $_GET['invoice'] ) ? sanitize_text_field( wp_unslash( $_GET['invoice'] ) ) : '';
		$shown = null;
		foreach ( $invoices as $inv ) {
			$inv_id = (string) ( $inv['invoiceId'] ?? '' );
			if ( ( '' !== $sel && $inv_id === $sel ) || ( '' === $sel && null === $shown && 'issued' === ( $inv['status'] ?? '' ) ) ) {
				$shown = $inv;
			}
		}
		$status = array(
			'issued'    => __( 'Awaiting payment', 'masterkasa' ),
			'paid'      => __( 'Paid', 'masterkasa' ),
			'cancelled' => __( 'Cancelled', 'masterkasa' ),
		);
		if ( $shown ) {
			self::render_invoice( (array) $shown, $c );
		}
		echo '<table class="widefat striped masterkasa-invoices"><thead><tr><th>' . esc_html__( 'Invoice', 'masterkasa' ) . '</th><th>' . esc_html__( 'Amount', 'masterkasa' ) . '</th><th>' . esc_html__( 'Status', 'masterkasa' ) . '</th><th>' . esc_html__( 'Issued', 'masterkasa' ) . '</th><th>' . esc_html__( 'Pay by', 'masterkasa' ) . '</th></tr></thead><tbody>';
		foreach ( $invoices as $inv ) {
			$id = (string) ( $inv['invoiceId'] ?? '' );
			echo '<tr data-invoice="' . esc_attr( $id ) . '"><td><a href="' . esc_url( Page::url( Module::TAB, array( 'invoice' => $id ) ) ) . '">' . esc_html( (string) ( $inv['number'] ?? $id ) ) . '</a></td><td>' . esc_html( (string) ( $inv['amount'] ?? '' ) . ' ' . __( 'UAH', 'masterkasa' ) ) . '</td><td>' . esc_html( $status[ $inv['status'] ?? '' ] ?? (string) ( $inv['status'] ?? '' ) ) . '</td><td>' . esc_html( self::when( $inv['issuedAt'] ?? null ) ) . '</td><td>' . esc_html( self::when( $inv['dueAt'] ?? null ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Payment details and QR of one invoice.
	 *
	 * @param array<string,mixed> $inv Invoice.
	 * @param array<string,mixed> $c   Cache.
	 * @return void
	 */
	private static function render_invoice( array $inv, array $c ) {
		$id   = (string) ( $inv['invoiceId'] ?? '' );
		$text = isset( $c['texts'][ $id ] ) && is_string( $c['texts'][ $id ] ) ? $c['texts'][ $id ] : null;
		/* translators: %s: invoice number. */
		echo '<div class="masterkasa-invoice masterkasa-box" data-invoice="' . esc_attr( $id ) . '"><div class="masterkasa-invoice-main"><h4>' . esc_html( sprintf( __( 'Invoice %s', 'masterkasa' ), (string) ( $inv['number'] ?? $id ) ) ) . '</h4>';
		if ( null !== $text ) {
			echo '<pre class="masterkasa-invoice-text">' . esc_html( $text ) . '</pre>';
			echo '<button type="button" class="button" data-masterkasa-copy-text="' . esc_attr( $text ) . '" data-copied="' . esc_attr__( 'Copied', 'masterkasa' ) . '">' . esc_html__( 'Copy payment details', 'masterkasa' ) . '</button>';
		} else {
			Page::button( 'masterkasa_billing_text', __( 'Show payment details', 'masterkasa' ), 'secondary', array( 'invoice' => $id ) );
		}
		echo '</div>';
		if ( 'issued' === ( $inv['status'] ?? '' ) ) {
			echo '<div class="masterkasa-invoice-qr-box"><img class="masterkasa-invoice-qr" src="' . esc_url( Rest::url( $id ) ) . '" width="200" height="200" alt="' . esc_attr__( 'Payment QR code (NBU)', 'masterkasa' ) . '"><p class="description">' . esc_html__( 'Scan in your banking app to pay.', 'masterkasa' ) . '</p></div>';
		}
		echo '</div>';
	}

	/**
	 * Ledger of payments and charges (newest first, from the local copy).
	 *
	 * @param array<string,mixed> $c Cache.
	 * @return void
	 */
	private static function render_ledger( array $c ) {
		echo '<h3>' . esc_html__( 'Payments and charges', 'masterkasa' ) . '</h3>';
		$rows = array_reverse( (array) $c['ledger'] );
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'No payments or charges yet.', 'masterkasa' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped masterkasa-ledger"><thead><tr><th>' . esc_html__( 'Date', 'masterkasa' ) . '</th><th>' . esc_html__( 'Operation', 'masterkasa' ) . '</th><th>' . esc_html__( 'Amount', 'masterkasa' ) . '</th><th>' . esc_html__( 'Balance after', 'masterkasa' ) . '</th></tr></thead><tbody>';
		foreach ( array_slice( $rows, 0, 50 ) as $e ) {
			$e = (array) $e;
			echo '<tr data-type="' . esc_attr( (string) ( $e['type'] ?? '' ) ) . '"><td>' . esc_html( self::when( $e['createdAt'] ?? null, true ) ) . '</td><td>' . esc_html( self::entry_label( $e ) ) . '</td><td>' . esc_html( (string) ( $e['amount'] ?? '' ) ) . '</td><td>' . esc_html( (string) ( $e['balanceAfter'] ?? '' ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Previous periods.
	 *
	 * @param array<string,mixed> $c Cache.
	 * @return void
	 */
	private static function render_periods( array $c ) {
		echo '<h3>' . esc_html__( 'Previous periods', 'masterkasa' ) . '</h3>';
		$closed = array_filter(
			(array) $c['periods'],
			static function ( $p ) {
				return is_array( $p ) && 'closed' === ( $p['status'] ?? '' );
			}
		);
		if ( ! $closed ) {
			echo '<p>' . esc_html__( 'Your billing history will appear here.', 'masterkasa' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Period', 'masterkasa' ) . '</th><th>' . esc_html__( 'Receipts', 'masterkasa' ) . '</th><th>' . esc_html__( 'Amount', 'masterkasa' ) . '</th></tr></thead><tbody>';
		foreach ( $closed as $p ) {
			echo '<tr><td>' . esc_html( self::when( $p['startsAt'] ?? null ) . ' – ' . self::when( $p['endsAt'] ?? null ) ) . '</td><td>' . esc_html( (string) (int) ( $p['operations'] ?? 0 ) ) . '</td><td>' . esc_html( (string) ( $p['charged'] ?? '0.00' ) . ' ' . __( 'UAH', 'masterkasa' ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Low balance threshold.
	 *
	 * @param array<string,mixed> $o Response of GET /v1/billing.
	 * @return void
	 */
	private static function render_threshold( array $o ) {
		if ( ! is_array( $o['lowBalance'] ?? null ) ) {
			return;
		}
		echo '<h3>' . esc_html__( 'Low balance warning', 'masterkasa' ) . '</h3><p class="description">' . esc_html__( 'When the balance drops below the threshold, Kasa emails the owner and MasterKasa shows a notice. 0.00 turns the warning off.', 'masterkasa' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="masterkasa-filters"><input type="hidden" name="action" value="masterkasa_billing_threshold">';
		wp_nonce_field( 'masterkasa_billing_threshold' );
		echo '<label>' . esc_html__( 'Threshold, UAH', 'masterkasa' ) . '<input type="text" class="masterkasa-amount" inputmode="decimal" name="threshold" value="' . esc_attr( (string) $o['lowBalance']['threshold'] ) . '"></label>';
		echo '<input type="submit" class="button" value="' . esc_attr__( 'Save', 'masterkasa' ) . '"></form>';
	}

	/**
	 * Refresh button.
	 *
	 * @return void
	 */
	public static function refresh() {
		Actions::guard( 'masterkasa_billing_refresh' );
		try {
			Cache::refresh();
			Page::notice( 'success', __( 'The balance is updated from Kasa.', 'masterkasa' ) );
		} catch ( KasaException $e ) {
			Page::notice( 'error', self::error_text( $e ) );
		}
		Actions::back( Module::TAB );
	}

	/**
	 * Create invoice button.
	 *
	 * @return void
	 */
	public static function invoice() {
		Actions::guard( 'masterkasa_billing_invoice' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce is verified in guard().
		$amount = Invoices::normalize_amount( isset( $_POST['amount'] ) ? sanitize_text_field( wp_unslash( $_POST['amount'] ) ) : '' );
		if ( null === $amount ) {
			Page::notice( 'error', __( 'Enter an amount greater than zero, for example 500 or 500.00.', 'masterkasa' ) );
			Actions::back( Module::TAB );
		}
		try {
			$res = Invoices::create( (string) $amount );
			$inv = $res['invoice'];
			$id  = (string) ( $inv['invoiceId'] ?? '' );
			$c   = Cache::get();
			if ( '' !== $id && isset( $inv['text'] ) && is_string( $inv['text'] ) ) {
				$c['texts'][ $id ] = $inv['text'];
				Cache::put( $c );
			}
			Cache::refresh_quietly();
			/* translators: %s: invoice number. */
			Page::notice( 'success', sprintf( $res['created'] ? __( 'Invoice %s is created. Pay it by the details below.', 'masterkasa' ) : __( 'Invoice %s was already created by this request.', 'masterkasa' ), (string) ( $inv['number'] ?? $id ) ) );
			Actions::back( Module::TAB, array( 'invoice' => $id ) );
		} catch ( KasaException $e ) {
			Page::notice( 'error', self::error_text( $e ) );
		}
		Actions::back( Module::TAB );
	}

	/**
	 * Show payment details button of an old invoice.
	 *
	 * @return void
	 */
	public static function text() {
		Actions::guard( 'masterkasa_billing_text' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce is verified in guard().
		$id = isset( $_POST['invoice'] ) ? sanitize_text_field( wp_unslash( $_POST['invoice'] ) ) : '';
		try {
			$c                 = Cache::get();
			$c['texts'][ $id ] = Client::invoice_text( $id );
			Cache::put( $c );
		} catch ( KasaException $e ) {
			Page::notice( 'error', self::error_text( $e ) );
		}
		Actions::back( Module::TAB, array( 'invoice' => $id ) );
	}

	/**
	 * Low balance threshold.
	 *
	 * @return void
	 */
	public static function threshold() {
		Actions::guard( 'masterkasa_billing_threshold' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce is verified in guard().
		$raw = isset( $_POST['threshold'] ) ? sanitize_text_field( wp_unslash( $_POST['threshold'] ) ) : '';
		$raw = str_replace( array( ' ', ',' ), array( '', '.' ), $raw );
		if ( 1 !== preg_match( Invoices::AMOUNT, $raw ) || Money::to_kop( $raw ) > 10000000 ) {
			Page::notice( 'error', __( 'The threshold is a sum from 0.00 to 100000.00.', 'masterkasa' ) );
			Actions::back( Module::TAB );
		}
		try {
			$o             = Client::set_threshold( Money::fmt2( Money::to_kop( $raw ) ) );
			$c             = Cache::get();
			$c['overview'] = $o;
			Cache::put( $c );
			Page::notice( 'success', __( 'The low balance threshold is saved in Kasa.', 'masterkasa' ) );
		} catch ( KasaException $e ) {
			Page::notice( 'error', self::error_text( $e ) );
		}
		Actions::back( Module::TAB );
	}
}
