<?php
/**
 * Стадия 7: лента чека, периоды журнала,
 * шаги «Швидкого старту», один банер по приоритету, доставка email, экспорт и удаление данных.
 *
 * @package MasterKasa
 */

use MasterKasa\Admin\Banners;
use MasterKasa\Admin\Guide;
use MasterKasa\Admin\Period;
use MasterKasa\Privacy;
use MasterKasa\Receipts\Delivery;
use MasterKasa\Receipts\Tape;
use PHPUnit\Framework\TestCase;

/**
 * Без WordPress.
 */
final class JournalTest extends TestCase {

	// ── tape-layout ────────────────────────────────────────────────

	public function test_tape_header_address_wraps_and_centers() {
		$sep  = str_repeat( '-', 42 );
		$text = implode( "\n", array( '           ТОВ "ТрейдМіністр"', 'М. КИЇВ,  ПОДІЛЬСЬКИЙ РАЙОН ПР-Т СВОБОДИ, БУД. 5, КВ. (ОФІС) 154', 'ПН 45384395', $sep, '              ФІСКАЛЬНИЙ ЧЕК' ) );
		$t    = Tape::layout( $text );
		$this->assertSame( 42, $t['cols'] );
		foreach ( $t['lines'] as $l ) {
			$this->assertLessThanOrEqual( 42, mb_strlen( $l ) );
		}
		$end     = array_search( 'ПН 45384395', $t['lines'], true );
		$address = array_map( 'trim', array_slice( $t['lines'], 1, $end - 1 ) );
		$this->assertSame( 'М. КИЇВ, ПОДІЛЬСЬКИЙ РАЙОН ПР-Т СВОБОДИ, БУД. 5, КВ. (ОФІС) 154', implode( ' ', $address ) );
		$this->assertCount( 2, $address );
		$this->assertSame( ' ', mb_substr( $t['lines'][1], 0, 1 ) );
	}

	public function test_tape_body_keeps_indent() {
		$sep   = str_repeat( '-', 42 );
		$short = '  1.000 шт x 9500.00          9500.00 Б';
		$t     = Tape::layout( implode( "\n", array( $sep, '  Дуже довга назва товару, що не вміщається в один рядок стрічки', $short ) ) );
		$this->assertSame( $sep, $t['lines'][0] );
		foreach ( array_slice( $t['lines'], 1, -1 ) as $l ) {
			$this->assertStringStartsWith( '  ', $l );
			$this->assertLessThanOrEqual( 42, mb_strlen( $l ) );
		}
		$this->assertSame( $short, end( $t['lines'] ) );
	}

	public function test_tape_without_separator_cuts_long_word() {
		$url = 'https://kasa-api.masterkit.ua/public/receipts/910218d10d1b56609b7d74b3e28b8487';
		$t   = Tape::layout( $url );
		$this->assertSame( 42, $t['cols'] );
		foreach ( $t['lines'] as $l ) {
			$this->assertLessThanOrEqual( 42, mb_strlen( $l ) );
		}
		$this->assertSame( $url, implode( '', $t['lines'] ) );
		$this->assertSame( 24, Tape::layout( "X-звіт\nЗміна 3" )['cols'], 'короткий текст не растягивается' );
	}

	public function test_tape_svg_escapes_and_labels() {
		$svg = Tape::svg( "<b>ЧЕК</b>\n" . str_repeat( '-', 30 ), true, 'QR' );
		$this->assertStringContainsString( '&lt;b&gt;ЧЕК&lt;/b&gt;', $svg );
		$this->assertStringContainsString( 'role="img"', $svg );
		$this->assertStringContainsString( 'masterkasa-tape-qr', $svg );
		$this->assertStringNotContainsString( '<b>', $svg );
	}

	// ── date-range (Europe/Kyiv) ─────────────────────────────────────

	public function test_period_ranges() {
		$tz = new DateTimeZone( 'Europe/Kyiv' );
		$this->assertSame( '2026-09-20T21:00:00+00:00', gmdate( 'c', Period::start_of_day( '2026-09-21', $tz ) ) );
		$this->assertSame( '2026-09-21', Period::local_day( strtotime( '2026-09-20T21:30:00Z' ), $tz ) );
		$now = strtotime( '2026-09-21T06:19:00Z' );
		$r   = Period::resolve( null, null, null, $tz, $now );
		$this->assertSame( 'today', $r['kind'] );
		$this->assertTrue( $r['start'] <= strtotime( '2026-09-21T05:59:00Z' ) && strtotime( '2026-09-21T05:59:00Z' ) < $r['end'] );
		$this->assertGreaterThan( strtotime( '2026-09-20T19:29:00Z' ), $r['start'] );
		$this->assertSame( '2026-09-21', Period::start_of_week_day( '2026-09-24' ) );
		$this->assertSame( '2026-09-21', Period::start_of_week_day( '2026-09-21' ) );
		$w = Period::resolve( 'week', null, null, $tz, strtotime( '2026-09-24T10:00:00Z' ) );
		$this->assertSame( array( '2026-09-21', '2026-09-24' ), array( $w['from'], $w['to'] ) );
		$c = Period::resolve( 'custom', '2026-09-01', '2026-09-02', $tz, $now );
		$this->assertSame( '2026-08-31T21:00:00+00:00', gmdate( 'c', $c['start'] ) );
		$this->assertSame( '2026-09-02T21:00:00+00:00', gmdate( 'c', $c['end'] ) );
		$x = Period::resolve( 'custom', '2026-09-10', '2026-09-01', $tz, $now );
		$this->assertSame( array( '2026-09-10', '2026-09-10' ), array( $x['from'], $x['to'] ), 'перепутанные даты' );
		$a = Period::resolve( 'all', null, null, $tz, $now );
		$this->assertNull( $a['start'] );
		$this->assertNull( $a['end'] );
		$this->assertSame( '2026-11-30T22:00:00+00:00', gmdate( 'c', Period::start_of_day( '2026-12-01', $tz ) ), 'зимнее время' );
		$this->assertSame( '2027-01-01', Period::add_days( '2026-12-31', 1 ) );
		$this->assertSame( 'today', Period::resolve( 'weird', null, null, $tz, $now )['kind'] );
	}

	// ── «Швидкий старт» ─────────────────────────────────────────────────────

	public function test_guide_steps() {
		$steps = Guide::steps_from( array( 'connect' => true, 'test' => true ) );
		$this->assertSame( array( 'connect', 'test', 'key', 'register', 'mode' ), array_keys( $steps ) );
		$this->assertSame( 'key', Guide::first_open( $steps ) );
		$this->assertFalse( Guide::complete( $steps ) );
		$all = Guide::steps_from( array_fill_keys( Guide::ORDER, true ) );
		$this->assertTrue( Guide::complete( $all ) );
		$this->assertNull( Guide::first_open( $all ) );
		$this->assertArrayNotHasKey( 'balance', $all, 'шаг, который нельзя выполнить, не попадает в список' );
	}

	// ── Один банер по приоритету ─────────────────────────────────────────────

	private static function state( array $o = array() ) {
		return $o + array(
			'connected'      => true,
			'status'         => 'READY',
			'error'          => '',
			'confirm_keys'   => 0,
			'offer_required' => false,
			'offer_limited'  => false,
			'key_days'       => 300,
			'new_methods'    => array(),
			'funds'          => array( 'count' => 0, 'details' => array() ),
			'none_on'        => false,
			'currency'       => 'UAH',
			'sign_error'     => false,
			'cred_expiry'    => null,
			'offline'        => false,
			'failed'         => 0,
		);
	}

	public function test_banner_priority() {
		$this->assertNull( Banners::pick( self::state() ) );
		$this->assertSame( 'site_url_changed', Banners::pick( self::state( array( 'status' => 'SITE_URL_CHANGED', 'failed' => 3 ) ) ) );
		$this->assertSame( 'setup_running', Banners::pick( self::state( array( 'status' => 'CONNECTED', 'failed' => 3 ) ) ) );
		$this->assertSame( 'sign_error', Banners::pick( self::state( array( 'sign_error' => true, 'failed' => 2, 'cred_expiry' => array( 'name' => 'K', 'days' => 0 ) ) ) ) );
		$this->assertSame( 'key_expired', Banners::pick( self::state( array( 'failed' => 2, 'cred_expiry' => array( 'name' => 'K', 'days' => 0 ) ) ) ) );
		$this->assertSame( 'offline', Banners::pick( self::state( array( 'offline' => true, 'failed' => 2 ) ) ) );
		$this->assertSame( 'failed', Banners::pick( self::state( array( 'failed' => 2, 'cred_expiry' => array( 'name' => 'K', 'days' => 10 ) ) ) ) );
		$this->assertSame( 'cred_expiring', Banners::pick( self::state( array( 'cred_expiry' => array( 'name' => 'K', 'days' => 10 ), 'currency' => 'USD' ) ) ) );
		$this->assertSame( 'currency', Banners::pick( self::state( array( 'currency' => 'USD', 'offer_required' => true ) ) ) );
		$this->assertSame( 'offer_required', Banners::pick( self::state( array( 'offer_required' => true ) ) ) );
		$this->assertNull( Banners::pick( self::state( array( 'connected' => false, 'failed' => 9 ) ) ) );
	}

	// ── Доставка email ─────────────────────────────────────────

	public function test_delivery_states() {
		$p = array( 'delivery' => array( 'email' => 'a@b.ua' ) );
		$this->assertNull( Delivery::on_issue_state( array(), array() ), 'письмо не просили' );
		$this->assertSame( 'QUEUED', Delivery::on_issue_state( $p, array() ) );
		$this->assertSame( 'NOT_CONFIGURED', Delivery::on_issue_state( $p, array( array( 'code' => 'DELIVERY_CHANNEL_NOT_CONFIGURED', 'details' => array( 'channel' => 'email' ) ) ) ) );
		$this->assertSame( 'QUEUED', Delivery::on_issue_state( $p, array( array( 'code' => 'DELIVERY_CHANNEL_NOT_CONFIGURED', 'details' => array( 'channel' => 'sms' ) ) ) ), 'не тот канал' );
		$this->assertSame( 'SENT', Delivery::parse( array( 'deliveries' => array( array( 'channel' => 'email', 'status' => 'failed' ), array( 'channel' => 'email', 'status' => 'sent' ) ) ) )['state'], 'последняя доставка email' );
		$this->assertSame( 'FAILED', Delivery::parse( array( 'deliveries' => array( array( 'channel' => 'email', 'status' => 'cancelled' ) ) ) )['state'] );
		$this->assertNull( Delivery::parse( array( 'deliveries' => array( array( 'channel' => 'email', 'status' => 'queued' ) ) ) )['state'] );
		$this->assertNull( Delivery::parse( array() )['state'] );
	}

	// ── Персональные данные ─────────────────────────────────────────

	public function test_privacy_export_and_strip() {
		$row   = (object) array(
			'id'            => 7,
			'order_number'  => '1001',
			'type'          => 'SALE',
			'status'        => 'ISSUED',
			'fiscal_number' => 'TEST-1',
			'issued_at'     => '2026-11-19 10:00:00',
			'total_kop'     => 12000,
			'links'         => '{"dpsCheck":"https://cabinet.tax.gov.ua/x","public":"https://kasa/p"}',
		);
		$items = Privacy::export_items( array( $row ) );
		$this->assertSame( 'masterkasa-receipt-7', $items[0]['item_id'] );
		$values = array_column( $items[0]['data'], 'value' );
		$this->assertContains( '120.00 UAH', $values );
		$this->assertContains( 'https://kasa/p', $values );
		$this->assertContains( 'TEST-1', $values );
		$this->assertSame( '{"id":"r","items":[]}', Privacy::strip_delivery( '{"id":"r","delivery":{"email":"a@b.ua","name":"Олена"},"items":[]}' ) );
		$this->assertNull( Privacy::strip_delivery( '{"id":"r"}' ), 'менять нечего' );
	}
}
