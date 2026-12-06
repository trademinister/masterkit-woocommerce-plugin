<?php
/**
 * Курс НБУ.
 *
 * @package MasterKasa
 */

use MasterKasa\Receipts\Fx;
use MasterKasa\Receipts\FxError;
use MasterKasa\Receipts\Mapper;
use MasterKasa\Receipts\Money;
use PHPUnit\Framework\TestCase;

/**
 * Fx.
 */
final class FxTest extends TestCase {

	/** 44.6648 грн за доллар — официальный курс НБУ на 19.09.2026. */
	const RATE = 44664800;

	/** @var object */
	private $saved_wpdb;

	protected function setUp(): void {
		$this->saved_wpdb = $GLOBALS['wpdb'];
		// Таблица nbu_rates в памяти: get_var читает, INSERT IGNORE пишет.
		$GLOBALS['wpdb'] = new class() {
			/** @var string */
			public $prefix = 'wp_';
			/** @var array<string,int> */
			public $rates = array();
			/** @var int */
			public $inserts = 0;
			public function prepare( $q, ...$args ) {
				return array( $q, $args );
			}
			public function get_var( $p ) {
				$k = $p[1][1] . '|' . $p[1][2];
				return isset( $this->rates[ $k ] ) ? (string) $this->rates[ $k ] : null;
			}
			public function query( $p ) {
				++$this->inserts;
				$k = $p[1][1] . '|' . $p[1][2];
				if ( ! isset( $this->rates[ $k ] ) ) {
					$this->rates[ $k ] = (int) $p[1][3];
				}
				return 1;
			}
			public function insert( $table, $data ) {
				return 1;
			}
		};
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->saved_wpdb;
	}

	// ── fx ──────────────────────────────────────────────────────

	public function test_to_uah_rounds_to_kopiyka() {
		$this->assertSame( 4466, Fx::to_uah( 100, self::RATE ) );   // $1.00 → 44,66 грн.
		$this->assertSame( 45, Fx::to_uah( 1, self::RATE ) );       // 1 цент → 44,6648 коп → 45.
		$this->assertSame( 0, Fx::to_uah( 0, self::RATE ) );
		$this->assertSame( -4466, Fx::to_uah( -100, self::RATE ) ); // Симметрично для отрицательных.
		// Большая сумма не выходит за int64: 10 млн долларов.
		$this->assertSame( 44664800000, Fx::to_uah( 1000000000, self::RATE ) );
	}

	public function test_settlement_date_is_kyiv() {
		// 23:30 UTC 19 сентября = 02:30 20 сентября в Киеве.
		$this->assertSame( '2026-09-20', Fx::settlement_date( strtotime( '2026-09-19T23:30:00Z' ) ) );
		$this->assertSame( '2026-09-19', Fx::settlement_date( strtotime( '2026-09-19T10:00:00Z' ) ) );
		// Зима (UTC+2): 22:00 UTC 31 декабря — уже 1 января в Киеве, 21:59 — ещё 31-е.
		$this->assertSame( '2027-01-01', Fx::settlement_date( strtotime( '2026-12-31T22:00:00Z' ) ) );
		$this->assertSame( '2026-12-31', Fx::settlement_date( strtotime( '2026-12-31T21:59:59Z' ) ) );
	}

	public function test_total_is_built_from_converted_lines_and_source_untouched() {
		$source    = self::usd_order();
		$converted = Fx::convert_snapshot( $source, self::RATE, '2026-09-19' );
		$this->assertSame( 'UAH', $converted['currency'] );
		$lines = 0;
		foreach ( $converted['lines'] as $l ) {
			$lines += $l['unit_kop'] * $l['quantity'] - $l['discount_kop'];
		}
		foreach ( $converted['shipping'] as $s ) {
			$lines += $s['price_kop'];
		}
		$this->assertSame( $lines, $converted['total_kop'] );
		$this->assertSame( $converted['total_kop'], $converted['transaction']['amount_kop'] );
		// Исходный снимок не меняется.
		$this->assertSame( 'USD', $source['currency'] );
		$this->assertSame( 25000, $source['lines'][0]['unit_kop'] );
		$this->assertSame(
			array(
				'currency'         => 'USD',
				'date'             => '2026-09-19',
				'rate_micro'       => self::RATE,
				'source_total_kop' => 57000,
			),
			$converted['fx']
		);
	}

	// ── Разбор ответа НБУ ───────────────────────────────────────────────

	public function test_rate_string_parsed_without_float() {
		$this->assertSame( 44664800, Fx::parse_rate( '44.6648' ) );
		$this->assertSame( 49571700, Fx::parse_rate( '49.5717' ) );
		$this->assertSame( 1000000, Fx::parse_rate( '1' ) );
		$this->assertSame( 123457, Fx::parse_rate( '0.1234565' ) ); // Седьмой знак — half-up.
		$this->assertSame( 1, Fx::parse_rate( '0.000001' ) );
		$this->assertNull( Fx::parse_rate( '0' ) );
		$this->assertNull( Fx::parse_rate( '-1.5' ) );
		$this->assertNull( Fx::parse_rate( '4.46e1' ) );
		$this->assertNull( Fx::parse_rate( '' ) );
		$this->assertSame( '44.6648', Fx::format_rate( 44664800 ) );
		$this->assertSame( '1.0000', Fx::format_rate( 1000000 ) );
		$this->assertSame( '0.123457', Fx::format_rate( 123457 ) );
	}

	public function test_live_nbu_fixture() {
		// Живой ответ НБУ 19.11.2026 (tests/unit/fixtures/nbu-eur-20261119.json): rate — число JSON.
		$body = (string) file_get_contents( __DIR__ . '/fixtures/nbu-eur-20261119.json' );
		$this->assertSame( 49571700, Fx::parse_response( $body, 'EUR' ) );
		$this->assertNull( Fx::parse_response( $body, 'USD' ), 'в ответе нет нужной валюты' );
	}

	public function test_bad_responses_are_no_rate() {
		$this->assertNull( Fx::parse_response( "[\n]\n", 'EUR' ), 'будущая дата / неизвестная валюта' );
		$this->assertNull( Fx::parse_response( '', 'EUR' ) );
		$this->assertNull( Fx::parse_response( '<html><body>Service unavailable</body></html>', 'EUR' ) );
		$this->assertNull( Fx::parse_response( '{"cc":"EUR","rate":49.5}', 'EUR' ), 'не массив' );
		$this->assertNull( Fx::parse_response( '[{"cc":"EUR","rate":0}]', 'EUR' ), 'rate = 0' );
		$this->assertNull( Fx::parse_response( '[{"cc":"EUR","rate":-1}]', 'EUR' ) );
		$this->assertNull( Fx::parse_response( '[{"cc":"EUR"}]', 'EUR' ) );
		$this->assertSame( 41123400, Fx::parse_response( '[{"cc":"USD","rate":41.1234},{"cc":"EUR","rate":49.5}]', 'USD' ) );
	}

	public function test_rate_cached_once_per_currency_and_date() {
		$calls = 0;
		$fetch = static function ( $url ) use ( &$calls ) {
			++$calls;
			TestCase::assertSame( 'https://bank.gov.ua/NBUStatService/v1/statdirectory/exchange?valcode=EUR&date=20261119&json', $url );
			return array(
				'code' => 200,
				'body' => (string) file_get_contents( __DIR__ . '/fixtures/nbu-eur-20261119.json' ),
			);
		};
		$this->assertSame( 49571700, Fx::rate( 'eur', '2026-11-19', $fetch ) );
		$this->assertSame( 49571700, Fx::rate( 'EUR', '2026-11-19', $fetch ) );
		$this->assertSame( 1, $calls, 'второй чек того же дня берёт курс из таблицы' );
		$this->assertSame( 1, $GLOBALS['wpdb']->inserts );
	}

	public function test_rate_errors() {
		$cases = array(
			'пустой ответ'     => array(
				'code' => 200,
				'body' => '[]',
			),
			'страница ошибки'  => array(
				'code' => 200,
				'body' => '<html>Error</html>',
			),
			'редирект'         => array(
				'code' => 302,
				'body' => '',
			),
			'500'              => array(
				'code' => 500,
				'body' => '',
			),
			'сеть или таймаут' => new WP_Error( 'http_request_failed', 'timeout' ),
		);
		foreach ( $cases as $name => $res ) {
			try {
				Fx::rate(
					'EUR',
					'2026-11-20',
					static function () use ( $res ) {
						return $res;
					}
				);
				$this->fail( 'нет FxError: ' . $name );
			} catch ( FxError $e ) {
				$this->assertSame( 'EUR', $e->currency, $name );
				$this->assertSame( '2026-11-20', $e->date, $name );
			}
		}
		$this->assertSame( 0, $GLOBALS['wpdb']->inserts, 'без курса в таблицу ничего не пишется' );
		$this->expectException( FxError::class );
		Fx::rate( 'EURO', '2026-11-20', static function () {} );
	}

	// ── Заказ EUR с налогом сверху и fee; возврат по курсу продажи ─────────

	public function test_eur_order_with_tax_on_top_and_fee_adds_up() {
		$converted = Fx::convert_snapshot( self::eur_order(), 49571700, '2026-11-19' );
		$mapped    = Mapper::map_order( $converted, self::vat(), self::settings(), 'r1', 'paid' );
		$sum       = 0;
		foreach ( $mapped['body']['items'] as $i ) {
			$sum += Money::strict( $i['price'] ) * (int) round( (float) $i['quantity'] ) - ( isset( $i['discounts'] ) ? Money::strict( $i['discounts'][0]['sum'] ) : 0 );
		}
		$this->assertSame( $converted['total_kop'], $sum, 'строки чека = итог' );
		$this->assertSame( $converted['total_kop'], $mapped['total_kop'] );
		// Известная ловушка: итог без налога сверху расходится со строками больше допуска.
		$naive = 0;
		foreach ( $converted['lines'] as $l ) {
			$naive += $l['unit_kop'] * $l['quantity'] - $l['discount_kop'];
		}
		foreach ( $converted['shipping'] as $s ) {
			$naive += $s['price_kop'];
		}
		$this->assertGreaterThan( Mapper::MAX_ROUNDING_KOP, $converted['total_kop'] - $naive );
	}

	public function test_refund_uses_sale_rate() {
		$converted = Fx::convert_snapshot( self::eur_order(), 49571700, '2026-11-19' );
		$sale      = Mapper::map_order( $converted, self::vat(), self::settings(), 'r1', 'paid' );
		$fx        = $converted['fx'];
		$sale_args = array(
			'items'    => $sale['body']['items'],
			'payments' => $sale['body']['payments'],
			'line_map' => $sale['line_map'],
		);
		// Весь заказ: сумма возврата = гривневый итог продажи, копейка в копейку.
		$all = Fx::convert_refund(
			array(
				'refund_id'        => '9',
				'lines'            => array(
					array(
						'item_id'  => 'l1',
						'quantity' => 2,
					),
				),
				'fees'             => array( 'f1' ),
				'shipping_kop'     => 1200,
				'shipping_item_id' => 's1',
				'amount_kop'       => 25800,
				'gateway'          => 'liqpay',
			),
			$fx,
			$sale['total_kop']
		);
		$this->assertSame( $sale['total_kop'], $all['amount_kop'] );
		$body = Mapper::map_refund( $all, $sale_args );
		$this->assertSame( Money::fmt2( $sale['total_kop'] ), $body['payments'][0]['sum'] );
		// Одна единица из двух: 120.00 EUR (100 + 20 налога) по курсу продажи.
		$one = Fx::convert_refund(
			array(
				'refund_id'    => '10',
				'lines'        => array(
					array(
						'item_id'  => 'l1',
						'quantity' => 1,
					),
				),
				'shipping_kop' => 0,
				'amount_kop'   => 12000,
				'gateway'      => 'liqpay',
			),
			$fx,
			$sale['total_kop']
		);
		$this->assertSame( Fx::to_uah( 12000, 49571700 ), $one['amount_kop'] );
		$body = Mapper::map_refund( $one, $sale_args );
		$this->assertSame( Money::fmt2( $one['amount_kop'] ), $body['payments'][0]['sum'] );
	}

	// ── Данные ──────────────────────────────────────────────────────────

	/** Заказ в долларах: 2 × 250.00, скидка 30.00, доставка 100.00 = 570.00. */
	private static function usd_order() {
		return array(
			'id'             => '1001',
			'name'           => '#1001',
			'email'          => '',
			'first_name'     => null,
			'customer_label' => '',
			'currency'       => 'USD',
			'taxes_included' => true,
			'paid'           => true,
			'cancelled'      => false,
			'gateway'        => 'liqpay',
			'total_kop'      => 57000,
			'lines'          => array( self::line( 'l1', 2, 25000, 3000, 0 ) ),
			'shipping'       => array(
				array(
					'id'        => 's1',
					'title'     => 'Нова пошта',
					'price_kop' => 10000,
					'tax_kop'   => 0,
					'tax_rate'  => null,
				),
			),
			'fees'           => array(),
			'transaction'    => array(
				'id'           => '77',
				'gateway'      => 'liqpay',
				'amount_kop'   => 57000,
				'processed_at' => null,
			),
		);
	}

	/**
	 * Заказ в евро, налог сверху 20 %: 2 × 100.00 (+40.00), fee 5.00 (+1.00), доставка 10.00 (+2.00) = 258.00.
	 */
	private static function eur_order() {
		$o                   = self::usd_order();
		$o['currency']       = 'EUR';
		$o['taxes_included'] = false;
		$o['total_kop']      = 25800;
		$o['lines']          = array( self::line( 'l1', 2, 10000, 0, 4000, 20.0 ) );
		$o['fees']           = array(
			array(
				'id'        => 'f1',
				'name'      => 'Пакування',
				'price_kop' => 500,
				'tax_kop'   => 100,
				'tax_rate'  => 20.0,
			),
		);
		$o['shipping']       = array(
			array(
				'id'        => 's1',
				'title'     => 'Нова пошта',
				'price_kop' => 1000,
				'tax_kop'   => 200,
				'tax_rate'  => 20.0,
			),
		);
		return $o;
	}

	private static function line( $id, $qty, $unit, $discount, $tax, $rate = null ) {
		return array(
			'id'           => $id,
			'name'         => 'Товар',
			'sku'          => '',
			'variant_id'   => '',
			'barcode'      => '',
			'quantity'     => $qty,
			'unit_kop'     => $unit,
			'discount_kop' => $discount,
			'tax_kop'      => $tax,
			'tax_rate'     => $rate,
			'uktzed'       => null,
			'goods_type'   => null,
		);
	}

	private static function vat() {
		return array(
			'tax_groups'          => array(
				array(
					'letter' => 'А',
					'name'   => 'ПДВ',
					'type'   => 0,
					'prc'    => '20.00',
				),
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
	}

	private static function settings() {
		return array(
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
}
