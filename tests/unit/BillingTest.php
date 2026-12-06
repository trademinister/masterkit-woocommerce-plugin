<?php
/**
 * Модуль Billing: ярусы, подписи цены, прогноз, курсор журнала,
 * деньги строкой, защита от двойного счёта.
 *
 * @package MasterKasa
 */

use MasterKasa\Billing\Invoices;
use MasterKasa\Billing\Ledger;
use MasterKasa\Kasa\KasaException;
use PHPUnit\Framework\TestCase;

/**
 * Чистые функции модуля.
 */
final class BillingTest extends TestCase {

	/** Ярусы Kasa (migrations/0025*.sql:8–11). */
	const TIERS = array(
		array( 'from' => 1, 'upTo' => 100, 'unitPrice' => '1.00', 'blockPrice' => null ),
		array( 'from' => 101, 'upTo' => 200, 'unitPrice' => '0.50', 'blockPrice' => null ),
		array( 'from' => 201, 'upTo' => 3000, 'unitPrice' => null, 'blockPrice' => '50.00' ),
		array( 'from' => 3001, 'upTo' => null, 'unitPrice' => '0.10', 'blockPrice' => null ),
	);

	protected function setUp(): void {
		$GLOBALS['mk_options']    = array();
		$GLOBALS['mk_transients'] = array();
	}

	public function test_tier_index_matches_original(): void {
		foreach ( array( 0 => 0, 100 => 0, 101 => 1, 201 => 2, 3001 => 3, 50000 => 3 ) as $count => $want ) {
			$this->assertSame( $want, Ledger::tier_index( $count, self::TIERS ), "count $count" );
		}
		$this->assertSame( -1, Ledger::tier_index( 5, array() ) );
	}

	public function test_tier_kind_per_block_free(): void {
		$this->assertSame( array( 'per', '1.00' ), Ledger::tier_kind( self::TIERS[0] ) );
		$this->assertSame( array( 'block', '50.00' ), Ledger::tier_kind( self::TIERS[2] ) );
		$this->assertSame( array( 'free', '0.00' ), Ledger::tier_kind( array( 'from' => 1, 'upTo' => 10, 'unitPrice' => '0.00', 'blockPrice' => null ) ) );
		$this->assertSame( array( 'free', '0.00' ), Ledger::tier_kind( array( 'from' => 1, 'upTo' => 10, 'unitPrice' => null, 'blockPrice' => '0.00' ) ) );
	}

	public function test_days_left_from_charges_only(): void {
		$now = strtotime( '2026-11-19T12:00:00Z' );
		$this->assertNull( Ledger::days_left( array(), 10000, $now ), 'нет списаний — нет блока' );
		$this->assertNull( Ledger::days_left( array( array( 'type' => 'payment', 'amount' => '500.00', 'createdAt' => '2026-11-18T00:00:00Z' ) ), 50000, $now ) );
		$entries = array(
			array( 'type' => 'charge', 'amount' => '-1.00', 'createdAt' => '2026-11-10T12:00:00Z' ),
			array( 'type' => 'charge', 'amount' => '-9.00', 'createdAt' => '2026-11-19T10:00:00Z' ),
			array( 'type' => 'charge', 'amount' => '-100.00', 'createdAt' => '2026-09-01T00:00:00Z' ),
		);
		// 10.00 за 9 дней с первого списания окна: 500.00 хватит на 450 дней.
		$this->assertSame( 450, Ledger::days_left( $entries, 50000, $now ) );
		$this->assertNull( Ledger::days_left( $entries, 0, $now ), 'баланс 0 — нет прогноза' );
	}

	public function test_ledger_cursor_reads_ascending_pages_and_keeps_last(): void {
		$calls = array();
		$all   = array();
		for ( $i = 1; $i <= 130; $i++ ) {
			$all[] = array( 'seq' => (string) $i, 'type' => 'charge', 'amount' => '-1.00' );
		}
		$fetch = static function ( $cursor ) use ( &$calls, $all ) {
			$calls[] = $cursor;
			$from    = null === $cursor ? 0 : (int) $cursor;
			$page    = array_slice( $all, $from, 50 );
			return array(
				'entries'    => $page,
				'nextCursor' => count( $page ) === 50 ? (string) ( $from + 50 ) : null,
			);
		};
		$out = Ledger::sync( array(), null, $fetch );
		$this->assertSame( array( null, '50', '100' ), $calls );
		$this->assertSame( '130', $out['cursor'] );
		$this->assertCount( Ledger::KEEP, $out['entries'] );
		$this->assertSame( '31', $out['entries'][0]['seq'] );
		// Повтор от своего курсора: новых нет — курсор не сдвигается, дублей нет.
		$calls = array();
		$again = Ledger::sync( $out['entries'], $out['cursor'], $fetch );
		$this->assertSame( array( '130' ), $calls );
		$this->assertSame( '130', $again['cursor'] );
		$this->assertCount( Ledger::KEEP, $again['entries'] );
		// seq сравниваются как числа, а не строки: «9» раньше «10».
		$m = Ledger::merge( array( array( 'seq' => '10' ) ), array( array( 'seq' => '9' ), array( 'seq' => '10' ) ) );
		$this->assertSame( array( '9', '10' ), array_column( $m['entries'], 'seq' ) );
	}

	public function test_amount_is_a_string_without_float(): void {
		$this->assertSame( '500.00', Invoices::normalize_amount( '500' ) );
		$this->assertSame( '1000.50', Invoices::normalize_amount( '1 000,5' ) );
		$this->assertSame( '0.10', Invoices::normalize_amount( '0.1' ) );
		$this->assertSame( '20.30', Invoices::normalize_amount( '20.30' ) );
		$this->assertNull( Invoices::normalize_amount( '0' ) );
		$this->assertNull( Invoices::normalize_amount( '-5' ) );
		$this->assertNull( Invoices::normalize_amount( '1.234' ) );
		$this->assertNull( Invoices::normalize_amount( '1e3' ) );
	}

	public function test_double_click_gives_one_invoice(): void {
		$posts = 0;
		$post  = static function ( $amount ) use ( &$posts ) {
			++$posts;
			return array( 'invoiceId' => 'inv-' . $posts, 'number' => 'MK-2026-00000' . $posts, 'amount' => $amount, 'status' => 'issued', 'issuedAt' => gmdate( 'c' ) );
		};
		$list  = static function () {
			return array();
		};
		$a     = Invoices::create( '500.00', $post, $list );
		$b     = Invoices::create( '500.00', $post, $list );
		$this->assertSame( 1, $posts, 'второй клик не шлёт POST' );
		$this->assertTrue( $a['created'] );
		$this->assertFalse( $b['created'] );
		$this->assertSame( 'inv-1', $b['invoice']['invoiceId'] );
		Invoices::create( '700.00', $post, $list );
		$this->assertSame( 2, $posts, 'другая сумма — новый счёт' );
	}

	public function test_parallel_request_is_refused_while_locked(): void {
		$this->assertTrue( MasterKasa\Jobs::lock( 'billing_invoice', 60 ) );
		try {
			Invoices::create( '500.00', static function () {
				return array();
			}, static function () {
				return array();
			} );
			$this->fail( 'нет блокировки' );
		} catch ( KasaException $e ) {
			$this->assertSame( 'BILLING_INVOICE_BUSY', $e->error_code );
		}
	}

	public function test_network_error_finds_invoice_before_retry(): void {
		$posts = 0;
		$post  = static function ( $amount ) use ( &$posts ) {
			++$posts;
			throw new KasaException( 0, 'NETWORK', 'timeout', 'retry' );
		};
		$list  = static function () {
			return array(
				array( 'invoiceId' => 'old', 'amount' => '500.00', 'status' => 'issued', 'issuedAt' => gmdate( 'c', time() - 3600 ) ),
				array( 'invoiceId' => 'fresh', 'amount' => '500.00', 'status' => 'issued', 'issuedAt' => gmdate( 'c' ) ),
			);
		};
		$res   = Invoices::create( '500.00', $post, $list );
		$this->assertSame( 1, $posts, 'после сетевой ошибки POST не повторяется, если счёт найден' );
		$this->assertSame( 'fresh', $res['invoice']['invoiceId'] );
		$this->assertFalse( (bool) get_option( 'masterkasa_lock_billing_invoice' ), 'блокировка снята' );
	}

	public function test_kasa_rejection_is_not_retried(): void {
		$posts = 0;
		$post  = static function () use ( &$posts ) {
			++$posts;
			throw new KasaException( 409, 'BILLING_ISSUER_UNCONFIRMED', 'no', 'fix' );
		};
		try {
			Invoices::create( '500.00', $post, static function () {
				return array();
			} );
			$this->fail( 'нет ошибки' );
		} catch ( KasaException $e ) {
			$this->assertSame( 'BILLING_ISSUER_UNCONFIRMED', $e->error_code );
		}
		$this->assertSame( 1, $posts );
	}
}
