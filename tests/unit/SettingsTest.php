<?php
/**
 * Стадия 4: подсказки способов оплаты, санитизация, налоговые буквы, реквизиты товара.
 *
 * @package MasterKasa
 */

use MasterKasa\Product\Fields;
use MasterKasa\Settings\PaymentMethods;
use MasterKasa\Settings\TaxLetters;
use PHPUnit\Framework\TestCase;

/**
 * Чистые функции без WordPress.
 */
final class SettingsTest extends TestCase {

	/**
	 * Каждое правило RULES по названию шлюза.
	 */
	public function test_suggest_rules_by_title() {
		$cases = array(
			'Nova Pay'                => array( 'other_cashless', 'ПЛАТІЖ NOVAPAY', null ),
			'Оплата Нова Пошта'       => array( 'other_cashless', 'ПЛАТІЖ NOVAPAY', null ),
			'Укрпошта накладений'     => array( 'other_cashless', 'НАКЛАДЕНИЙ ПЛАТІЖ УКРПОШТА', null ),
			'Оплата частинами ПриватБанк' => array( 'other_cashless', 'ПЕРЕКАЗ БАНКІВСЬКОЇ УСТАНОВИ', null ),
			'Gift card'               => array( 'certificate', null, null ),
			'Bank transfer (IBAN)'    => array( 'account_transfer', null, null ),
			'Накладений платіж'       => array( 'other_cashless', 'ПЛАТІЖ NOVAPAY', null ),
			'Готівка'                 => array( 'cash', null, null ),
			'POS terminal'            => array( 'card', null, 'pos' ),
			'Something else'          => array( 'card', null, 'online' ),
		);
		foreach ( $cases as $title => $exp ) {
			$s = PaymentMethods::suggest( 'x_custom', $title );
			$this->assertSame( $exp[0], $s['means'], $title );
			$this->assertSame( $exp[1], $s['means_name'], $title );
			$this->assertSame( $exp[2], $s['card_channel'], $title );
			$this->assertSame( 'certificate' === $exp[0] ? 1 : 0, $s['fiscalize'], $title . ': включён только сертификат' );
		}
	}

	/**
	 * Таблица id WooCommerce проверяется раньше RULES.
	 */
	public function test_suggest_woo_ids() {
		$cod = PaymentMethods::suggest( 'cod', 'Cash on delivery' );
		$this->assertSame( array( 0, 'other_cashless', 'ПЛАТІЖ NOVAPAY', null, 'completed' ), array_values( $cod ), 'cod: NovaPay, гроші — при виконанні' );
		$this->assertSame( 'account_transfer', PaymentMethods::suggest( 'bacs', 'Direct bank transfer' )['means'] );
		$this->assertSame( 'payment', PaymentMethods::suggest( 'bacs', '' )['money_received'] );
		$cheque = PaymentMethods::suggest( 'cheque', 'Check payments' );
		$this->assertSame( array( 0, 'card', 'online' ), array( $cheque['fiscalize'], $cheque['means'], $cheque['card_channel'] ) );
		foreach ( array( 'liqpay', 'wayforpay', 'monobank', 'fondy', 'portmone' ) as $id ) {
			$s = PaymentMethods::suggest( $id, 'Cash register' );
			$this->assertSame( array( 'card', 'online', 0 ), array( $s['means'], $s['card_channel'], $s['fiscalize'] ), $id );
		}
		$this->assertSame( 'cash', PaymentMethods::suggest( 'cash_pickup', '' )['means'], 'RULES по id' );
	}

	public function test_sanitize() {
		$s = PaymentMethods::sanitize( array( 'means' => 'bitcoin', 'card_channel' => 'pos', 'fiscalize' => '1' ) );
		$this->assertSame( array( 1, 'card', null, 'pos', 'payment' ), array_values( $s ), 'неизвестное средство → card' );
		$s = PaymentMethods::sanitize( array( 'means' => 'cash', 'card_channel' => 'pos', 'means_name' => 'X' ) );
		$this->assertNull( $s['card_channel'], 'канал только у card' );
		$this->assertNull( $s['means_name'], 'название только у other_cashless' );
		$s = PaymentMethods::sanitize( array( 'means' => 'other_cashless', 'means_name' => '  платіж novapay ' . str_repeat( 'я', 200 ) ) );
		$this->assertSame( 128, mb_strlen( $s['means_name'] ) );
		$this->assertStringStartsWith( 'ПЛАТІЖ NOVAPAY ЯЯ', $s['means_name'], 'заглавными, кириллица тоже' );
		$this->assertNull( PaymentMethods::sanitize( array( 'means' => 'other_cashless', 'means_name' => '   ' ) )['means_name'] );
		$this->assertSame( 'online', PaymentMethods::sanitize( array( 'means' => 'card', 'card_channel' => 'x' ) )['card_channel'] );
		$this->assertSame( 'completed', PaymentMethods::sanitize( array( 'money_received' => 'completed' ) )['money_received'] );
		$this->assertSame( 'payment', PaymentMethods::sanitize( array( 'money_received' => 'later' ) )['money_received'] );
		$this->assertSame( 0, PaymentMethods::sanitize( array( 'fiscalize' => '0' ) )['fiscalize'] );
	}

	public function test_rate_key() {
		$this->assertSame( '20.00', TaxLetters::rate_key( '20.0000', 100 ) );
		$this->assertSame( '7.00', TaxLetters::rate_key( 7, 1 ) );
		$this->assertSame( '0.00', TaxLetters::rate_key( null, 100 ) );
		$this->assertSame( '0.00', TaxLetters::rate_key( 20, 0 ), 'налог строки 0 → без податку' );
		$this->assertSame( '14.50', TaxLetters::rate_key( '14.5', 1 ) );
	}

	public function test_letter_for() {
		$groups = array(
			array( 'letter' => 'А', 'name' => 'ПДВ', 'type' => 0, 'prc' => '20.00' ),
			array( 'letter' => 'Б', 'name' => 'Без ПДВ', 'type' => 0, 'prc' => '0.00' ),
			array( 'letter' => 'Д', 'name' => 'Акциз', 'type' => 1, 'prc' => '5.00' ),
		);
		$this->assertSame( 'Д', TaxLetters::letter_for( 20, 100, $groups, 'Б', array( '20.00' => 'Д' ) ), 'карта и буква есть в группах' );
		$this->assertSame( 'А', TaxLetters::letter_for( 20, 100, $groups, 'Б', array( '20.00' => 'Я' ) ), 'буквы из карты нет в кассе → поиск по prc' );
		$this->assertSame( 'Б', TaxLetters::letter_for( 0, 0, $groups, 'Б' ), '«0.00» → буква по умолчанию' );
		$this->assertSame( 'А', TaxLetters::letter_for( 20, 100, $groups, 'Б' ), 'группа type 0 по prc' );
		$this->assertSame( 'Б', TaxLetters::letter_for( 5, 100, $groups, 'Б' ), 'акциз type 1 не подходит → fallback' );
		$this->assertSame( 'Б', TaxLetters::letter_for( 7, 100, $groups, 'Б' ), 'нет группы → fallback' );
	}

	public function test_normalize_map_and_problem() {
		$this->assertSame( array( '20.00' => 'А' ), TaxLetters::normalize_map( array( '20.00' => 'А', '20' => 'Б', '7.00' => 'АБ', '0.00' => 1 ) ) );
		$groups = array( array( 'letter' => 'Б', 'name' => 'Без ПДВ', 'type' => 0, 'prc' => '0.00' ) );
		$this->assertNull( TaxLetters::letter_problem( $groups, array(), 'Б', null ) );
		$this->assertSame( 'А', TaxLetters::letter_problem( $groups, array(), 'А', null ), 'буквы по умолчанию нет в кассе' );
		$this->assertSame( 'В', TaxLetters::letter_problem( $groups, array(), 'Б', 'В' ), 'буквы доставки нет в кассе' );
		$this->assertNull( TaxLetters::letter_problem( array(), array(), 'А', null ), 'групп нет — проблемы не показываем' );
		$this->assertSame( 'Б — Без ПДВ (0%)', TaxLetters::group_label( $groups[0] ) );
		$this->assertSame( 'А — ПДВ (20%)', TaxLetters::group_label( array( 'letter' => 'А', 'name' => 'ПДВ', 'prc' => '20.00' ) ) );
	}

	public function test_uktzed() {
		$this->assertSame( '0402211100', Fields::normalize_uktzed_input( '0402 21 11 00' ) );
		$this->assertSame( '04022111', Fields::normalize_uktzed_input( '0402.21.11' ) );
		$this->assertNull( Fields::normalize_uktzed_input( '04022' ), '5 цифр — отказ' );
		$this->assertNull( Fields::normalize_uktzed_input( '04a2' ) );
		$this->assertSame( '', Fields::normalize_uktzed_input( '  ' ), 'пусто — удалить' );
		$this->assertSame( '0402211100', Fields::normalize_uktzed( '0402-21-11-00' ), 'при чтении — только цифры' );
		$this->assertNull( Fields::normalize_uktzed( '123' ) );
	}

	public function test_uktzed_csv_import_and_export() {
		// Excel срезает ведущий ноль у числа: нечётная длина — ноль потерян.
		$this->assertSame( '0402211100', Fields::restore_leading_zero( '402211100' ) );
		$this->assertSame( '0402', Fields::restore_leading_zero( '402' ) );
		$this->assertSame( '040221', Fields::restore_leading_zero( '40221' ) );
		$this->assertSame( '2402209000', Fields::restore_leading_zero( '2402209000' ), 'полный код не трогается' );
		$this->assertSame( '0402211100', Fields::normalize_uktzed_input( Fields::restore_leading_zero( '402 211 100' ) ) );
		$this->assertSame( '', Fields::restore_leading_zero( '' ), 'пусто — удалить, как раньше' );
		$this->assertNull( Fields::normalize_uktzed_input( Fields::restore_leading_zero( '12' ) ), '2 цифры — отказ' );
		// Значения, которые таблица приняла бы за формулу.
		$this->assertSame( "'=HYPERLINK(1)", Fields::csv_safe( '=HYPERLINK(1)' ) );
		$this->assertSame( "'-5", Fields::csv_safe( '-5' ) );
		$this->assertSame( "'@x", Fields::csv_safe( '@x' ) );
		$this->assertSame( 'Чай', Fields::csv_safe( 'Чай' ) );
		$this->assertSame( '', Fields::csv_safe( '' ) );
	}

	public function test_goods_type() {
		$this->assertSame( 'alcohol', Fields::normalize_goods_type( ' Alcohol ' ) );
		$this->assertSame( 'excise_other', Fields::normalize_goods_type( 'excise_other' ) );
		$this->assertNull( Fields::normalize_goods_type( 'beer' ) );
		$this->assertSame( array( 'alcohol', 'tobacco', 'fuel', 'excise_other' ), array_keys( Fields::goods_type_labels() ) );
	}

	public function test_receipt_name() {
		$this->assertSame( 'Чай зелений (Green tea)', Fields::receipt_name( 'Green tea', 'Чай зелений' ) );
		$this->assertSame( 'кава', Fields::receipt_name( 'Кава', 'кава' ), 'совпадение без учёта регистра — украинский вариант без скобок (uk || base)' );
		$this->assertSame( 'Tea', Fields::receipt_name( ' Tea ', null ) );
		$long = Fields::receipt_name( str_repeat( 'Ж', 300 ) );
		$this->assertSame( 256, mb_strlen( $long ) );
		$this->assertStringEndsWith( '…', $long );
	}
}
