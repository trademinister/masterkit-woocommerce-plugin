<?php
/**
 * Конвейер чеков: деньги, решение, тело чека, идентификаторы (фикстуры — массивы снимка заказа WC).
 *
 * @package MasterKasa
 */

use MasterKasa\Kasa\KasaException;
use MasterKasa\Receipts\Decide;
use MasterKasa\Receipts\Ids;
use MasterKasa\Receipts\Mapper;
use MasterKasa\Receipts\MapperError;
use MasterKasa\Receipts\Money;
use MasterKasa\Receipts\OrderSnapshot;
use MasterKasa\Receipts\Processor;
use PHPUnit\Framework\TestCase;

/**
 * Без WordPress.
 */
final class ReceiptsTest extends TestCase {

	// ── Фикстуры ─────────────────────────────

	private static function line( array $o = array() ) {
		return $o + array(
			'id'           => '1',
			'name'         => 'T-shirt',
			'sku'          => 'TS-1',
			'variant_id'   => '11',
			'barcode'      => '4820000000017',
			'quantity'     => 1,
			'unit_kop'     => 50000,
			'discount_kop' => 0,
			'tax_kop'      => 0,
			'tax_rate'     => null,
			'uktzed'       => null,
			'goods_type'   => null,
		);
	}

	private static function order( array $o = array() ) {
		return $o + array(
			'id'             => '1001',
			'name'           => '#1001',
			'email'          => 'buyer@example.com',
			'first_name'     => null,
			'customer_label' => '',
			'currency'       => 'UAH',
			'taxes_included' => true,
			'paid'           => true,
			'cancelled'      => false,
			'gateway'        => 'liqpay',
			'total_kop'      => 50000,
			'lines'          => array( self::line() ),
			'shipping'       => array(),
			'fees'           => array(),
			'transaction'    => array(
				'id'           => '77',
				'gateway'      => 'liqpay',
				'amount_kop'   => 50000,
				'processed_at' => '2026-09-18T10:01:00+00:00',
			),
		);
	}

	const NON_VAT = array(
		'tax_groups'          => array(
			array(
				'letter' => 'Б',
				'name'   => 'Без ПДВ',
				'type'   => 0,
				'prc'    => '0.00',
			),
		),
		'default_tax_letter'  => 'Б',
		'shipping_tax_letter' => null,
	);

	private static function vat() {
		return array(
			'tax_groups'          => array(
				array( 'letter' => 'А', 'name' => 'ПДВ', 'type' => 0, 'prc' => '20.00' ),
				array( 'letter' => 'Б', 'name' => 'Без ПДВ', 'type' => 0, 'prc' => '0.00' ),
				array( 'letter' => 'В', 'name' => 'ПДВ', 'type' => 0, 'prc' => '7.00' ),
			),
			'default_tax_letter'  => 'Б',
			'shipping_tax_letter' => null,
		);
	}

	private static function settings( array $o = array() ) {
		return $o + array(
			'shipping_item_name' => 'Доставка',
			'tax_letter_map'     => array(),
			'excise_labels'      => array(),
			'print'              => array(),
			'methods'            => array(
				'liqpay' => array(
					'fiscalize'    => 1,
					'means'        => 'card',
					'means_name'   => null,
					'card_channel' => 'online',
				),
			),
			'send_email'         => false,
		);
	}

	private static function map( array $order, array $register = self::NON_VAT, array $settings = array() ) {
		return Mapper::map_order( $order, $register, self::settings( $settings ), 'r1', 'paid' );
	}

	private function expect_error( $code, callable $fn ) {
		try {
			$fn();
			$this->fail( 'нет MapperError ' . $code );
		} catch ( MapperError $e ) {
			$this->assertSame( $code, $e->error_code );
			return $e;
		}
	}

	// ── money ───────────────────────────────────────────────────

	public function test_money() {
		$cases = array( '10.5' => 1050, '10.50' => 1050, '0.01' => 1, '1234' => 123400, '2.005' => 201, '2.004' => 200, '-3.20' => -320 );
		foreach ( $cases as $in => $kop ) {
			$this->assertSame( $kop, Money::to_kop( (string) $in ), (string) $in );
		}
		$this->assertSame( 0, Money::to_kop( null ) );
		$this->assertSame( '10.50', Money::fmt2( 1050 ) );
		$this->assertSame( '0.05', Money::fmt2( 5 ) );
		$this->assertSame( '0.00', Money::fmt2( 0 ) );
		$this->assertSame( '-3.20', Money::fmt2( -320 ) );
		$this->assertSame( '2.000', Money::fmt3( 2 ) );
		$this->assertSame( '1.500', Money::fmt3( 1.5 ) );
		$this->assertSame( 3, Money::div_round( 10, 3 ) );
		$this->assertSame( 6, Money::div_round( 11, 2 ) );
		$this->assertSame( 0, Money::div_round( 5, 0 ) );
		$this->expectException( InvalidArgumentException::class );
		Money::to_kop( '1,50' );
	}

	// ── ids ───────────────────────

	public function test_uuid_v5() {
		$this->assertSame( '2ed6657d-e927-568b-95e1-2665a8aea6a2', Ids::uuid_v5( 'www.example.com', '6ba7b810-9dad-11d1-80b4-00c04fd430c8' ), 'вектор RFC 4122 (DNS)' );
		$a = Ids::receipt_id_for( 't1', '1', '77', 'sale' );
		$this->assertSame( $a, Ids::receipt_id_for( 't1', '1', '77', 'sale' ) );
		$this->assertNotSame( $a, Ids::receipt_id_for( 't1', '1', '78', 'sale' ) );
		$this->assertNotSame( $a, Ids::receipt_id_for( 't1', '1', '77', 'return' ) );
		$this->assertNotSame( $a, Ids::receipt_id_for( 't2', '1', '77', 'sale' ), 'другая организация — другой id' );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $a );
	}

	// ── decide ──────────────────────────────────────────────────

	private static function input( array $o = array(), array $snap = array() ) {
		return $o + array(
			'mode'             => 'AUTO',
			'trigger'          => 'PAID',
			'enabled'          => array( 'liqpay' ),
			'topic'            => 'orders/paid',
			'snapshot'         => $snap + array(
				'paid'      => true,
				'cancelled' => false,
				'currency'  => 'UAH',
				'gateway'   => 'LiqPay',
			),
			'register'         => array( 'environment' => 'PRODUCTION', 'status' => 'READY' ),
			'offer_restricted' => false,
			'site_changed'     => false,
		);
	}

	private function reason( array $in ) {
		$d = Decide::decide( $in );
		return $d['create'] ? 'create' : $d['reason'];
	}

	public function test_decide() {
		$this->assertSame( 'create', $this->reason( self::input() ), 'оплачено, шлюз включён' );
		$table = array(
			array( 'PAID', 'orders/paid', 'create' ),
			array( 'PAID', 'orders/fulfilled', 'TRIGGER' ),
			array( 'FULFILLED', 'orders/paid', 'TRIGGER' ),
			array( 'FULFILLED', 'orders/fulfilled', 'create' ),
			array( 'PAID_OR_FULFILLED', 'orders/paid', 'create' ),
			array( 'PAID_OR_FULFILLED', 'orders/fulfilled', 'create' ),
		);
		foreach ( $table as $t ) {
			$this->assertSame( $t[2], $this->reason( self::input( array( 'trigger' => $t[0], 'topic' => $t[1] ) ) ), $t[0] . '×' . $t[1] );
		}
		$this->assertSame( 'MANUAL_MODE', $this->reason( self::input( array( 'mode' => 'MANUAL' ) ) ) );
		$this->assertSame( 'GATEWAY', $this->reason( self::input( array( 'enabled' => array( 'cod' ) ) ) ) );
		$this->assertSame( 'create', $this->reason( self::input( array( 'enabled' => array( ' LIQPAY ' ) ) ) ), 'регистр и пробелы не важны' );
		$this->assertSame( 'GATEWAY', $this->reason( self::input( array( 'enabled' => array() ) ) ) );
		$this->assertSame( 'NOT_PAID', $this->reason( self::input( array(), array( 'paid' => false ) ) ), 'не оплачено (COD до «Виконано»)' );
		$this->assertSame( 'create', $this->reason( self::input( array( 'mode' => 'MANUAL', 'topic' => 'manual', 'enabled' => array(), 'trigger' => 'FULFILLED' ) ) ), 'ручной не зависит от режима, тригера, шлюза' );
		$this->assertSame( 'CURRENCY', $this->reason( self::input( array(), array( 'currency' => 'EUR' ) ) ) );
		$this->assertSame( 'CANCELLED', $this->reason( self::input( array(), array( 'cancelled' => true ) ) ) );
		$this->assertSame( 'NO_ACTIVE_REGISTER', $this->reason( self::input( array( 'register' => null ) ) ) );
		$this->assertSame( 'REGISTER_NOT_READY', $this->reason( self::input( array( 'register' => array( 'environment' => 'PRODUCTION', 'status' => 'PENDING' ) ) ) ) );
		$this->assertSame( 'OFFER_NOT_ACCEPTED', $this->reason( self::input( array( 'offer_restricted' => true ) ) ), 'NO_SUBSCRIPTION → OFFER_NOT_ACCEPTED' );
		$this->assertSame( 'create', $this->reason( self::input( array( 'offer_restricted' => true, 'register' => array( 'environment' => 'LOCAL', 'status' => 'READY' ) ) ) ), 'тестовая касса — без оферты' );
		$this->assertSame( 'SITE_URL_CHANGED', $this->reason( self::input( array( 'site_changed' => true, 'register' => null ) ) ), 'адрес сменился — раньше кассы' );
		$this->assertSame( 'SITE_URL_CHANGED', $this->reason( self::input( array( 'site_changed' => true, 'register' => array( 'environment' => 'LOCAL', 'status' => 'READY' ) ) ) ), 'и для тестовой кассы' );
		$this->assertSame( array( 'MANUAL_MODE', 'TRIGGER' ), Decide::SILENT_SKIPS );
	}

	// ── mapper: налоговые буквы ──────────────────────────────────

	public function test_tax_letters() {
		$this->expect_error(
			'TAX_GROUPS_UNKNOWN',
			function () {
				self::map( self::order(), array( 'tax_groups' => array(), 'default_tax_letter' => 'Б', 'shipping_tax_letter' => null ) );
			}
		);
		$only_d = array(
			'tax_groups'          => array( array( 'letter' => 'Д', 'name' => 'Акциз', 'type' => 1, 'prc' => '5.00' ) ),
			'default_tax_letter'  => 'Б',
			'shipping_tax_letter' => null,
		);
		$e      = $this->expect_error(
			'TAX_LETTER_UNKNOWN',
			function () use ( $only_d ) {
				self::map( self::order(), $only_d );
			}
		);
		$this->assertSame( array( 'letter' => 'Б', 'groups' => 'Д' ), $e->details );
		$m = self::map( self::order(), $only_d, array( 'tax_letter_map' => array( '0.00' => 'Д' ) ) );
		$this->assertSame( array( 'Д' ), $m['body']['items'][0]['taxLetters'] );
	}

	// ── mapper: чек продажи ──────────────────────────────────────

	public function test_simple_card_receipt() {
		$m = self::map( self::order() );
		$this->assertSame(
			array(
				'lineId'     => '1',
				'name'       => 'T-shirt',
				'unit'       => 'шт',
				'quantity'   => '1.000',
				'price'      => '500.00',
				'taxLetters' => array( 'Б' ),
				'code'       => 'TS-1',
				'barcode'    => '4820000000017',
			),
			$m['body']['items'][0]
		);
		$this->assertSame(
			array(
				'means'    => 'card',
				'sum'      => '500.00',
				'acquirer' => array(
					'channel'          => 'online',
					'bankName'         => 'liqpay',
					'transactionId'    => '77',
					'posTransactionAt' => '2026-09-18T10:01:00+00:00',
				),
			),
			$m['body']['payments'][0]
		);
		$this->assertArrayNotHasKey( 'formCode', $m['body']['payments'][0] );
		$this->assertSame( '#1001', $m['body']['externalRef'] );
		$this->assertSame( array( 'orderId' => '1001', 'orderName' => '#1001', 'trigger' => 'paid' ), $m['body']['metadata'] );
		$this->assertArrayNotHasKey( 'delivery', $m['body'] );
		$this->assertSame( array( '1' => '1' ), $m['line_map'] );
		$this->assertSame( 'async', $m['body']['mode'] );
	}

	public function test_discounts_and_shipping() {
		$o = self::order(
			array(
				'lines'     => array(
					self::line( array( 'id' => '501', 'quantity' => 2, 'unit_kop' => 30000, 'discount_kop' => 6000 ) ),
					self::line( array( 'id' => '502', 'name' => 'Cap', 'sku' => '', 'variant_id' => '11', 'unit_kop' => 10000 ) ),
				),
				'shipping'  => array( array( 'id' => '9', 'title' => 'Нова Пошта', 'price_kop' => 7000, 'tax_kop' => 0, 'tax_rate' => null ) ),
				'total_kop' => 71000,
			)
		);
		$m = self::map( $o );
		$this->assertSame( array( '501', '502', 'ship-9' ), array_column( $m['body']['items'], 'lineId' ) );
		$this->assertSame( array( array( 'sum' => '60.00' ) ), $m['body']['items'][0]['discounts'] );
		$this->assertSame( '11', $m['body']['items'][1]['code'], 'без артикула — код варианта' );
		$this->assertSame( 'Доставка (Нова Пошта)', $m['body']['items'][2]['name'] );
		$this->assertSame( 'послуга', $m['body']['items'][2]['unit'] );
		$this->assertSame( '710.00', $m['body']['payments'][0]['sum'] );
		$this->assertSame( 'ship-9', $m['line_map']['shipping:9'] );
	}

	public function test_free_shipping_and_fully_discounted_lines_are_skipped() {
		$m = self::map(
			self::order(
				array(
					'lines'    => array( self::line(), self::line( array( 'id' => '2', 'discount_kop' => 50000 ) ) ),
					'shipping' => array( array( 'id' => '1', 'title' => 'Самовивіз', 'price_kop' => 0, 'tax_kop' => 0, 'tax_rate' => null ) ),
				)
			)
		);
		$this->assertSame( array( '1' ), array_column( $m['body']['items'], 'lineId' ) );
	}

	public function test_tax_on_top() {
		$o = self::order(
			array(
				'taxes_included' => false,
				'lines'          => array( self::line( array( 'quantity' => 3, 'unit_kop' => 1000, 'tax_kop' => 600, 'tax_rate' => 20.0 ) ) ),
				'total_kop'      => 3600,
			)
		);
		$i = self::map( $o, self::vat() )['body']['items'][0];
		$this->assertSame( array( '12.00', '3.000', array( 'А' ) ), array( $i['price'], $i['quantity'], $i['taxLetters'] ) );
	}

	public function test_rounding_and_big_difference() {
		$o = self::order(
			array(
				'lines'     => array( self::line( array( 'quantity' => 3, 'unit_kop' => 3333 ) ) ),
				'total_kop' => 9998,
			)
		);
		$this->assertSame( array( array( 'sum' => '0.01' ) ), self::map( $o )['body']['items'][0]['discounts'] );
		$this->expect_error(
			'TOTAL_MISMATCH',
			function () {
				self::map( self::order( array( 'total_kop' => 40000 ) ) );
			}
		);
		$e = $this->expect_error(
			'CURRENCY',
			function () {
				self::map( self::order( array( 'currency' => 'USD' ) ) );
			}
		);
		$this->assertStringContainsString( 'гривн', $e->getMessage() );
	}

	public function test_email_and_name() {
		$this->assertArrayNotHasKey( 'delivery', self::map( self::order() )['body'], 'настройка выключена' );
		$m = self::map( self::order( array( 'first_name' => "  Олена \n  Марія\t" ) ), self::NON_VAT, array( 'send_email' => true ) );
		$this->assertSame( array( 'email' => 'buyer@example.com', 'name' => 'Олена Марія' ), $m['body']['delivery'] );
		$m = self::map( self::order( array( 'first_name' => '' ) ), self::NON_VAT, array( 'send_email' => true ) );
		$this->assertSame( array( 'email' => 'buyer@example.com' ), $m['body']['delivery'], 'пустое имя — без name' );
		$m = self::map( self::order( array( 'email' => 'not-an-email' ) ), self::NON_VAT, array( 'send_email' => true ) );
		$this->assertArrayNotHasKey( 'delivery', $m['body'] );
		$this->assertSame( 'Іван', Mapper::recipient_name( "Іван\x00\x7f" ) );
		$this->assertSame( 100, mb_strlen( (string) Mapper::recipient_name( str_repeat( 'Я', 150 ) ) ) );
		foreach ( array( 'a@b.ua', '+380 (67) 123-45-67', '   ', null ) as $bad ) {
			$this->assertNull( Mapper::recipient_name( $bad ) );
		}
	}

	// ── mapper: доставка ──────────────────────────────────────────

	public function test_shipping_rules() {
		$m = self::map(
			self::order(
				array(
					'shipping'  => array( array( 'id' => '1', 'title' => 'Нова Пошта', 'price_kop' => 8000, 'tax_kop' => 0, 'tax_rate' => null ) ),
					'total_kop' => 58000,
				)
			)
		);
		$this->assertSame( array( 'lineId' => 'ship-1', 'name' => 'Доставка (Нова Пошта)', 'unit' => 'послуга', 'quantity' => '1.000', 'price' => '80.00', 'taxLetters' => array( 'Б' ) ), $m['body']['items'][1] );
		$this->assertSame( '580.00', $m['body']['payments'][0]['sum'] );
		$two = self::map(
			self::order(
				array(
					'shipping'  => array(
						array( 'id' => '3', 'title' => 'Кур\'єр', 'price_kop' => 7000, 'tax_kop' => 0, 'tax_rate' => null ),
						array( 'id' => '4', 'title' => 'Пакування', 'price_kop' => 1500, 'tax_kop' => 0, 'tax_rate' => null ),
					),
					'total_kop' => 58500,
				)
			)
		);
		$this->assertSame( array( '1', 'ship-3', 'ship-4' ), array_column( $two['body']['items'], 'lineId' ) );
		$top = self::map(
			self::order(
				array(
					'taxes_included' => false,
					'lines'          => array( self::line( array( 'unit_kop' => 10000, 'tax_kop' => 2000, 'tax_rate' => 20.0 ) ) ),
					'shipping'       => array( array( 'id' => '1', 'title' => 'Доставка кур\'єром', 'price_kop' => 5000, 'tax_kop' => 1000, 'tax_rate' => 20.0 ) ),
					'total_kop'      => 18000,
				)
			),
			self::vat()
		);
		$this->assertSame( array( '60.00', array( 'А' ), 'Доставка кур\'єром' ), array( $top['body']['items'][1]['price'], $top['body']['items'][1]['taxLetters'], $top['body']['items'][1]['name'] ), 'налог доставки сверху, без тавтологии в названии' );
		$empty = self::map(
			self::order(
				array(
					'shipping'  => array( array( 'id' => '1', 'title' => '', 'price_kop' => 100, 'tax_kop' => 0, 'tax_rate' => null ) ),
					'total_kop' => 50100,
				)
			),
			self::NON_VAT,
			array( 'shipping_item_name' => 'Послуга доставки' )
		);
		$this->assertSame( 'Послуга доставки', $empty['body']['items'][1]['name'] );
	}

	// ── mapper: средства оплаты ──────────────────────────────────

	public function test_payment_means() {
		$cod = self::map( self::order( array( 'gateway' => 'cod' ) ), self::NON_VAT, array( 'methods' => array( 'cod' => array( 'means' => 'other_cashless', 'means_name' => 'платіж novapay', 'card_channel' => null ) ) ) );
		$this->assertSame( array( 'means' => 'other_cashless', 'meansName' => 'ПЛАТІЖ NOVAPAY', 'sum' => '500.00' ), $cod['body']['payments'][0], 'название заглавными, без acquirer' );
		$pos = self::map( self::order( array( 'transaction' => null ) ), self::NON_VAT, array( 'methods' => array( 'liqpay' => array( 'means' => 'card', 'card_channel' => 'pos' ) ) ) );
		$this->assertSame( array( 'channel' => 'pos' ), $pos['body']['payments'][0]['acquirer'] );
		$cash = self::map( self::order( array( 'gateway' => 'cash_pickup' ) ), self::NON_VAT, array( 'methods' => array() ) );
		$this->assertSame( array( 'means' => 'cash', 'sum' => '500.00' ), $cash['body']['payments'][0], 'неизвестный шлюз — подсказка RULES' );
		$other = Mapper::payment_means( array( 'means' => 'other_cashless', 'means_name' => '' ) );
		$this->assertSame( 'ІНШИЙ БЕЗГОТІВКОВИЙ ЗАСІБ', $other['meansName'] );
	}

	// ── mapper: реквизиты и акциз ────────────────────────────────

	public function test_requisites() {
		$o = self::order( array( 'lines' => array( self::line( array( 'sku' => 'ART-7', 'uktzed' => '2402 20 90 00' ) ) ) ) );
		$i = self::map( $o )['body']['items'][0];
		$this->assertSame( array( 'ART-7', '4820000000017', '2402209000' ), array( $i['code'], $i['barcode'], $i['uktzed'] ) );
		$off = self::map( $o, self::NON_VAT, array( 'print' => array( 'sku' => false, 'variant_code' => false, 'barcode' => false, 'uktzed' => false ) ) )['body']['items'][0];
		$this->assertArrayNotHasKey( 'code', $off );
		$this->assertArrayNotHasKey( 'barcode', $off );
		$this->assertArrayNotHasKey( 'uktzed', $off );
		$no_sku = self::map( self::order( array( 'lines' => array( self::line( array( 'sku' => '' ) ) ) ) ), self::NON_VAT, array( 'print' => array( 'variant_code' => false ) ) )['body']['items'][0];
		$this->assertArrayNotHasKey( 'code', $no_sku, 'без артикула и с выключенным кодом варианта — без кода' );
		$empty = self::map( self::order( array( 'lines' => array( self::line( array( 'sku' => '', 'variant_id' => '', 'barcode' => '12', 'uktzed' => '123' ) ) ) ) ) )['body']['items'][0];
		$this->assertSame( array( 'lineId', 'name', 'unit', 'quantity', 'price', 'taxLetters' ), array_keys( $empty ), 'пустые и неверные реквизиты не печатаются' );
	}

	public function test_excise() {
		$tob = self::map( self::order( array( 'lines' => array( self::line( array( 'uktzed' => '2402209000', 'goods_type' => 'tobacco' ) ) ) ) ) )['body']['items'][0];
		$this->assertSame( 'tobacco', $tob['goodsType'] );
		$alc = self::order(
			array(
				'lines'     => array( self::line( array( 'quantity' => 2, 'unit_kop' => 25000, 'goods_type' => 'alcohol', 'uktzed' => '2203000100' ) ) ),
				'total_kop' => 50000,
			)
		);
		$e   = $this->expect_error(
			'EXCISE_LABELS_REQUIRED',
			function () use ( $alc ) {
				self::map( $alc );
			}
		);
		$this->assertSame( array( array( 'lineItemId' => '1', 'name' => 'T-shirt', 'quantity' => 2, 'given' => 0 ) ), json_decode( $e->details['lines'], true ) );
		$ok = self::map( $alc, self::NON_VAT, array( 'excise_labels' => array( '1' => array( ' AAA1 ', 'AAA2', '' ) ) ) )['body']['items'][0];
		$this->assertSame( array( 'AAA1', 'AAA2' ), $ok['exciseLabels'] );
	}

	// ── WooCommerce: fee ──────────────────────────────────────────────────

	public function test_fee_positive_is_service_line() {
		$m = self::map(
			self::order(
				array(
					'fees'      => array( array( 'id' => '31', 'name' => 'Комісія накладеного платежу', 'price_kop' => 2000, 'tax_kop' => 0, 'tax_rate' => null ) ),
					'total_kop' => 52000,
				)
			)
		);
		$this->assertSame( array( 'lineId' => 'fee-31', 'name' => 'Комісія накладеного платежу', 'unit' => 'послуга', 'quantity' => '1.000', 'price' => '20.00', 'taxLetters' => array( 'Б' ) ), $m['body']['items'][1] );
		$this->assertSame( 'fee-31', $m['line_map']['fee:31'] );
	}

	public function test_fee_negative_is_spread_as_discount() {
		$m = self::map(
			self::order(
				array(
					'lines'     => array(
						self::line( array( 'id' => '1', 'unit_kop' => 30000 ) ),
						self::line( array( 'id' => '2', 'unit_kop' => 10000 ) ),
					),
					'fees'      => array( array( 'id' => '40', 'name' => 'Знижка', 'price_kop' => -1001, 'tax_kop' => 0, 'tax_rate' => null ) ),
					'total_kop' => 38999,
				)
			)
		);
		$this->assertCount( 2, $m['body']['items'], 'отрицательный fee — не строка' );
		$this->assertSame( array( 'sum' => '7.51' ), $m['body']['items'][0]['discounts'][0], '3/4 скидки и остаток копейки — самой дорогой строке' );
		$this->assertSame( array( 'sum' => '2.50' ), $m['body']['items'][1]['discounts'][0] );
	}

	// ── WooCommerce: цена строки ───────────────────────────────────────────

	public function test_line_amounts_with_tax_in_price_and_coupon() {
		// 20%: цена 100.00 с налогом (83.33 + 16.67), купон 10% → 75.00 + 15.00.
		$a = OrderSnapshot::line_amounts( 8333, 1667, 7500, 1500, 1, 1, true );
		$this->assertSame( array( 'unit_kop' => 10000, 'discount_kop' => 1000, 'tax_kop' => 1500 ), $a );
		// 7%: 3 × 53.50 с налогом (150.00 + 10.50), купон 5.35 → 145.00 + 10.15.
		$b = OrderSnapshot::line_amounts( 15000, 1050, 14500, 1015, 3, 3, true );
		$this->assertSame( array( 'unit_kop' => 5350, 'discount_kop' => 535, 'tax_kop' => 1015 ), $b );
		$m = self::map(
			self::order(
				array(
					'lines'     => array(
						self::line( array( 'id' => '1', 'tax_rate' => 20.0 ) + $a ),
						self::line( array( 'id' => '2', 'quantity' => 3, 'tax_rate' => 7.0 ) + $b ),
					),
					'total_kop' => 9000 + 15515,
				)
			),
			self::vat()
		);
		$this->assertSame( array( array( 'А' ), array( 'В' ) ), array_column( $m['body']['items'], 'taxLetters' ) );
		$this->assertSame( '245.15', $m['body']['payments'][0]['sum'] );
		// Без налога в цене: налог сверху.
		$c = OrderSnapshot::line_amounts( 10000, 2000, 9000, 1800, 1, 1, false );
		$this->assertSame( array( 'unit_kop' => 10000, 'discount_kop' => 1000, 'tax_kop' => 1800 ), $c );
		// Частичный возврат строки: share на текущее количество.
		$d = OrderSnapshot::line_amounts( 30000, 0, 27000, 0, 3, 2, true );
		$this->assertSame( array( 'unit_kop' => 10000, 'discount_kop' => 2000, 'tax_kop' => 0 ), $d );
	}

	// ── mapper: возвраты ────────────────────────────────────────────

	private static function sale() {
		$m = self::map(
			self::order(
				array(
					'lines'     => array( self::line( array( 'quantity' => 2, 'unit_kop' => 30000, 'discount_kop' => 6000 ) ) ),
					'shipping'  => array( array( 'id' => 's1', 'title' => 'Нова Пошта', 'price_kop' => 7000, 'tax_kop' => 0, 'tax_rate' => null ) ),
					'total_kop' => 61000,
				)
			)
		);
		return array(
			'items'    => $m['body']['items'],
			'payments' => $m['body']['payments'],
			'line_map' => $m['line_map'],
		);
	}

	private static function refund( array $o ) {
		return $o + array(
			'refund_id'        => '99',
			'lines'            => array(),
			'fees'             => array(),
			'shipping_kop'     => 0,
			'shipping_item_id' => '',
			'amount_kop'       => 0,
			'gateway'          => 'liqpay',
		);
	}

	public function test_refund_by_lines() {
		$r = Mapper::map_refund( self::refund( array( 'lines' => array( array( 'item_id' => '1', 'quantity' => 1 ) ), 'amount_kop' => 27000 ) ), self::sale() );
		$this->assertSame( array( 'lines' => array( array( 'lineId' => '1', 'quantity' => '1.000' ) ), 'payments' => array( array( 'means' => 'card', 'sum' => '270.00' ) ), 'mode' => 'async' ), $r );
		$r = Mapper::map_refund( self::refund( array( 'lines' => array( array( 'item_id' => '1', 'quantity' => 2 ) ), 'shipping_kop' => 7000, 'shipping_item_id' => 's1', 'amount_kop' => 61000 ) ), self::sale() );
		$this->assertSame( array( array( 'lineId' => '1', 'quantity' => '2.000' ), array( 'lineId' => 'ship-s1', 'quantity' => '1.000' ) ), $r['lines'] );
		$r = Mapper::map_refund( self::refund( array( 'shipping_kop' => 7000, 'shipping_item_id' => 's1', 'amount_kop' => 7000 ) ), self::sale() );
		$this->assertSame( array( array( 'lineId' => 'ship-s1', 'quantity' => '1.000' ) ), $r['lines'], 'только доставка' );
		$this->expect_error(
			'RETURN_AMOUNT_MISMATCH',
			function () {
				Mapper::map_refund( self::refund( array( 'lines' => array( array( 'item_id' => '1', 'quantity' => 1 ) ), 'amount_kop' => 20000 ) ), self::sale() );
			}
		);
		$this->expect_error(
			'RETURN_UNMATCHED',
			function () {
				Mapper::map_refund( self::refund( array( 'lines' => array( array( 'item_id' => '777', 'quantity' => 1 ) ), 'amount_kop' => 100 ) ), self::sale() );
			}
		);
	}

	public function test_refund_amount_only() {
		$r = Mapper::map_refund( self::refund( array( 'amount_kop' => 61000 ) ), self::sale() );
		$this->assertSame( array( array( 'lineId' => '1', 'quantity' => '2.000' ), array( 'lineId' => 'ship-s1', 'quantity' => '1.000' ) ), $r['lines'], 'сумма = весь чек → все строки' );
		$r = Mapper::map_refund( self::refund( array( 'amount_kop' => 34000 ) ), self::sale(), array( '1' => 1 ) );
		$this->assertSame( array( array( 'lineId' => '1', 'quantity' => '1.000' ), array( 'lineId' => 'ship-s1', 'quantity' => '1.000' ) ), $r['lines'], 'остаток после возврата одной единицы' );
		$e = $this->expect_error(
			'RETURN_UNMATCHED',
			function () {
				Mapper::map_refund( self::refund( array( 'amount_kop' => 15000 ) ), self::sale() );
			}
		);
		$this->assertStringContainsString( 'ручний', $e->getMessage(), 'часть суммы без строк — на ручной разбор' );
	}

	public function test_refund_fee_line() {
		$m      = self::map(
			self::order(
				array(
					'fees'      => array( array( 'id' => '31', 'name' => 'Комісія', 'price_kop' => 2000, 'tax_kop' => 0, 'tax_rate' => null ) ),
					'total_kop' => 52000,
				)
			)
		);
		$sale   = array(
			'items'    => $m['body']['items'],
			'payments' => $m['body']['payments'],
			'line_map' => $m['line_map'],
		);
		$r      = Mapper::map_refund( self::refund( array( 'fees' => array( '31' ), 'amount_kop' => 2000 ) ), $sale );
		$this->assertSame( array( array( 'lineId' => 'fee-31', 'quantity' => '1.000' ) ), $r['lines'] );
	}

	// ── Формат ────────────────────────────────────────────────────────────

	public function test_formats() {
		$m = self::map(
			self::order(
				array(
					'taxes_included' => false,
					'lines'          => array( self::line( array( 'quantity' => 3, 'unit_kop' => 3333, 'tax_kop' => 1, 'tax_rate' => 20.0 ) ) ),
					'shipping'       => array( array( 'id' => '1', 'title' => 'НП', 'price_kop' => 5, 'tax_kop' => 0, 'tax_rate' => null ) ),
					'total_kop'      => 10005,
				)
			),
			self::vat()
		);
		foreach ( $m['body']['items'] as $i ) {
			$this->assertMatchesRegularExpression( '/^\d+\.\d{2}$/', $i['price'] );
			$this->assertMatchesRegularExpression( '/^\d+\.\d{3}$/', $i['quantity'] );
			foreach ( isset( $i['discounts'] ) ? $i['discounts'] : array() as $d ) {
				$this->assertMatchesRegularExpression( '/^\d+\.\d{2}$/', $d['sum'] );
			}
		}
		$this->assertMatchesRegularExpression( '/^\d+\.\d{2}$/', $m['body']['payments'][0]['sum'] );
	}

	// ── Процессор: решения по ошибкам ───────────────────────────────────────

	private static function row( array $o = array() ) {
		return (object) ( $o + array(
			'status'       => 'PENDING',
			'attempts'     => 0,
			'created_at'   => gmdate( 'Y-m-d H:i:s', time() - 60 ),
			'operation_id' => null,
		) );
	}

	public function test_waiting_funds() {
		$e          = new KasaException( 402, 'BILLING_INSUFFICIENT_FUNDS', 'no money', 'stop', array( 'available' => '0.50', 'required' => '1.20' ) );
		$d          = Processor::error_fields( self::row(), $e );
		$this->assertSame( 'WAITING_FUNDS', $d['fields']['status'] );
		$this->assertSame( array( 'available' => '0.50', 'required' => '1.20' ), $d['payload'] );
		$this->assertGreaterThan( time() + 3500, strtotime( $d['fields']['next_attempt_at'] . ' UTC' ), 'повтор через час' );
		$old = Processor::error_fields( self::row( array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 31 * 86400 ) ) ), $e );
		$this->assertSame( array( 'FAILED', 'EXHAUSTED' ), array( $old['fields']['status'], $old['fields']['last_error_code'] ), 'после 30 дней' );
		$young = Processor::error_fields( self::row( array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 2 * 86400 ) ) ), $e );
		$this->assertSame( 'WAITING_FUNDS', $young['fields']['status'], 'окно 24 ч к пополнению не относится' );
	}

	public function test_wait_without_operation_id_is_retry() {
		$d = Processor::error_fields( self::row(), new KasaException( 503, 'SIGNING_IN_PROGRESS', 'busy', 'wait' ) );
		$this->assertSame( 'PENDING', $d['fields']['status'], 'иначе «вечный SUBMITTED»' );
		$e               = new KasaException( 409, 'SIGNING_IN_PROGRESS', 'busy', 'wait' );
		$e->operation_id = 'op1';
		$this->assertSame( 'SUBMITTED', Processor::error_fields( self::row(), $e )['fields']['status'] );
	}

	public function test_error_kinds() {
		$this->assertSame( 'PENDING', Processor::error_fields( self::row(), new KasaException( 0, 'NETWORK', 'x', 'retry' ) )['fields']['status'] );
		$old = self::row( array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 25 * 3600 ) ) );
		$this->assertSame( array( 'FAILED', 'EXHAUSTED' ), array_values( array_intersect_key( Processor::error_fields( $old, new KasaException( 503, 'X', 'x' ) )['fields'], array_flip( array( 'status', 'last_error_code' ) ) ) ) );
		$this->assertSame( 'RECONCILE', Processor::error_fields( self::row(), new KasaException( 409, 'SIGNING_OUTCOME_UNKNOWN', 'x', 'reconcile' ) )['fields']['status'] );
		$shift = Processor::error_fields( self::row(), new KasaException( 409, 'SHIFT_CLOSING', 'x', 'stop' ) );
		$this->assertSame( array( 'FAILED', 'SHIFT_CLOSING' ), array( $shift['fields']['status'], $shift['fields']['last_error_code'] ), 'отказ смены сохранён Kasa — без автоповтора' );
		$val = new KasaException( 422, 'RECEIPT_REQUISITES_MISSING', 'x', 'fix', array( 'issues' => array( array( 'path' => 'items[0].uktzed' ) ) ) );
		$f   = Processor::error_fields( self::row(), $val )['fields'];
		$this->assertSame( 'FAILED', $f['status'] );
		$this->assertStringContainsString( 'items[0].uktzed', $f['error_details'] );
		$lost = Processor::error_fields( self::row(), new KasaException( 403, 'SOURCE_NOT_ALLOWED', 'x', 'fix' ) );
		$this->assertTrue( $lost['wipe_key'], 'отозванный ключ кассы — стереть и перевыпустить' );
		$this->assertArrayNotHasKey( 'status', $lost['fields'] );
	}

	public function test_cashier_is_frozen() {
		$reg = (object) array( 'cashier_name' => 'Іваненко І.' );
		$p   = Processor::freeze_cashier( array( 'id' => 'r1' ), $reg );
		$this->assertSame( 'Іваненко І.', $p['cashierName'] );
		$reg->cashier_name = 'Петренко П.';
		$this->assertSame( 'Іваненко І.', Processor::freeze_cashier( $p, $reg )['cashierName'], 'смена подписанта не меняет тело' );
		$this->assertSame( 2, Processor::poll_delay( 1 ) );
		$this->assertSame( 30, Processor::poll_delay( 6 ) );
		$this->assertSame( 60, Processor::poll_delay( 7 ) );
	}
}
