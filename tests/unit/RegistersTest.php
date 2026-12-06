<?php
/**
 * Стадия 6: ключи, проверка ключа, кассы, заявления, налоговые группы, доступ бухгалтера, КАТОТТГ, письма.
 * Без сети.
 *
 * @package MasterKasa
 */

use MasterKasa\Dictionaries\Katottg;
use MasterKasa\Kasa\KasaException;
use MasterKasa\Keys\Credentials;
use MasterKasa\Keys\Verification;
use MasterKasa\Mail\Outbox;
use MasterKasa\Reader\Access;
use MasterKasa\Registers\Registry;
use MasterKasa\Registers\Shifts;
use MasterKasa\Registers\TaxGroups;
use MasterKasa\Registers\Wizard;
use PHPUnit\Framework\TestCase;

/**
 * Без WordPress.
 */
final class RegistersTest extends TestCase {

	protected function tearDown(): void {
		$GLOBALS['mk_filters'] = array();
	}

	// ── Имя реквизитов ────────────────

	public function test_next_ref() {
		$this->assertSame( 'main', Credentials::next_ref( array() ) );
		$this->assertSame( 'main', Credentials::next_ref( array( 'key-2-abc' ) ) );
		$this->assertSame( 'key-2-' . base_convert( '1000', 10, 36 ), Credentials::next_ref( array( 'main' ), 1000 ), 'отключённый main имя не освобождает' );
		$taken = array( 'main', 'key-3-' . base_convert( '5', 10, 36 ) );
		$this->assertSame( 'key-4-' . base_convert( '5', 10, 36 ), Credentials::next_ref( $taken, 5 ), 'имя-дубль пропускается' );
	}

	public function test_return_kind() {
		$this->assertSame( 'connected', Credentials::return_kind( array( 'credential' => 'connected' ) ) );
		$this->assertSame( 'rotated', Credentials::return_kind( array( 'credential' => 'rotated' ) ) );
		$this->assertNull( Credentials::return_kind( array( 'credential' => 'evil' ) ) );
		$this->assertNull( Credentials::return_kind( array() ) );
	}

	public function test_credential_status_and_subject() {
		$this->assertSame( array( 'ACTIVE', 'FROZEN', 'DELETED', 'DELETED', 'ERROR' ), array_map( array( Credentials::class, 'map_status' ), array( 'active', 'frozen', 'deleted', 'tombstoned', 'weird' ) ) );
		$this->assertSame( 'Олена', Credentials::subject_name( array( 'subject' => 'Олена' ) ) );
		$this->assertSame( 'Петро', Credentials::subject_name( array( 'subject' => array( 'commonName' => 'Петро' ) ) ) );
		$this->assertSame( '45384395', Credentials::subject_tax_id( array( 'subject' => array( 'edrpou' => '45384395', 'drfo' => '1234567890' ) ) ) );
		$this->assertSame( '1234567890', Credentials::subject_tax_id( array( 'drfo' => '1234567890' ) ) );
	}

	// ── Проблема ключа (problemFromError) ──────────────

	public function test_problem_from_error() {
		$cases = array(
			array( 403, 'FORBIDDEN', 'Потрібне підтвердження MFA', 'MFA_REQUIRED' ),
			array( 409, 'DS_TWO_FACTOR_REQUIRED', 'x', 'TWO_FACTOR' ),
			array( 409, 'CABINET_ACCESS_DENIED', 'Електронний кабінет відхилив підпис', 'CABINET_ACCESS_DENIED' ),
			array( 503, 'CABINET_UNAVAILABLE', 'x', 'CABINET_UNAVAILABLE' ),
			array( 409, 'CABINET_TIN_MISMATCH', 'x', 'TIN_MISMATCH' ),
			array( 409, 'SIGNING_FAILED', 'x', 'KEY_REJECTED' ),
			array( 409, 'CABINET_SYNC_FAILED', 'x', 'UNKNOWN' ),
		);
		foreach ( $cases as $c ) {
			$this->assertSame( $c[3], Verification::problem_from_error( new KasaException( $c[0], $c[1], $c[2] ) ), $c[1] );
		}
		$this->assertNull( Verification::problem_from_error( null ) );
		$this->assertTrue( Verification::is_refusal( 'DS_UNAUTHORIZED' ) );
		$this->assertTrue( Verification::is_refusal( 'CREDENTIAL_SIGN_CHECK_FAILED' ) );
		$this->assertFalse( Verification::is_refusal( 'NETWORK' ) );
	}

	// ── Автопроверка ──────────────────

	private static function cred( array $o ) {
		return (object) ( $o + array(
			'status'          => 'ACTIVE',
			'sign_error_code' => null,
			'dps_status'      => 'unknown',
			'cabinet_access'  => null,
			'created_at'      => gmdate( 'Y-m-d H:i:s', time() - 3600 ),
			'dps_checked_at'  => gmdate( 'Y-m-d H:i:s', time() - 60 ),
		) );
	}

	public function test_recheck_windows() {
		$now = time();
		$this->assertFalse( Verification::due( self::cred( array() ), $now, false ), 'только что проверен — рано' );
		$this->assertTrue( Verification::due( self::cred( array( 'dps_checked_at' => gmdate( 'Y-m-d H:i:s', $now - 901 ) ) ), $now, false ), 'через 15 мин' );
		$four = gmdate( 'Y-m-d H:i:s', $now - 4 * 3600 );
		$this->assertFalse( Verification::due( self::cred( array( 'created_at' => $four, 'dps_checked_at' => gmdate( 'Y-m-d H:i:s', $now - 900 ) ) ), $now, false ), 'после 3 ч — не каждые 15 мин' );
		$this->assertTrue( Verification::due( self::cred( array( 'created_at' => $four, 'dps_checked_at' => gmdate( 'Y-m-d H:i:s', $now - 3601 ) ) ), $now, false ), 'ежечасно' );
		$this->assertFalse( Verification::due( self::cred( array( 'created_at' => gmdate( 'Y-m-d H:i:s', $now - 49 * 3600 ), 'dps_checked_at' => gmdate( 'Y-m-d H:i:s', $now - 7200 ) ) ), $now, false ), 'после 48 ч — нет' );
		$this->assertFalse( Verification::due( self::cred( array( 'dps_status' => 'registered', 'dps_checked_at' => gmdate( 'Y-m-d H:i:s', $now - 9999 ) ) ), $now, false ), 'зарегистрирован — не нужно' );
		$this->assertFalse( Verification::due( self::cred( array( 'dps_checked_at' => gmdate( 'Y-m-d H:i:s', $now - 9999 ) ) ), $now, true ), 'отказ реквизитов — сама не проверяет' );
		$this->assertTrue( Verification::due( self::cred( array( 'dps_checked_at' => Verification::NEVER ) ), $now, true ), 'новые реквизиты — проверить' );
		$this->assertFalse( Verification::due( self::cred( array( 'sign_error_code' => 'DS_UNAUTHORIZED', 'dps_checked_at' => Verification::NEVER ) ), $now, false ), 'отказ подписи — не повторять' );
	}

	// ── Кассы ──────────────────────────────────────────────────────────────

	public function test_registrar_status_and_groups() {
		$this->assertSame( array( 'READY', 'READY', 'BLOCKED', 'PENDING' ), array_map( array( Registry::class, 'map_registrar_status' ), array( 'ready', 'active', 'needs_attention', 'connecting' ) ) );
		$this->assertNull( Registry::tax_groups_from_kasa( 'x' ), 'не массив — не трогать копию' );
		$this->assertSame(
			array(
				array(
					'letter' => 'Д',
					'name'   => 'Акциз',
					'type'   => 1,
					'prc'    => '5.00',
				),
			),
			Registry::tax_groups_from_kasa(
				array(
					array( 'letter' => 'Д', 'name' => 'Акциз', 'type' => 1, 'prc' => '5.00' ),
					array( 'letter' => 'ДД', 'name' => 'x', 'type' => 0, 'prc' => '0.00' ),
					array( 'letter' => 'Е', 'name' => 'x', 'type' => 7, 'prc' => '0.00' ),
				)
			)
		);
	}

	public function test_activation_needs_register_key() {
		$reg = (object) array(
			'status'              => 'READY',
			'connected'           => 1,
			'registrar_id'        => 'r1',
			'environment'         => 'PRODUCTION',
			'register_key_cipher' => null,
		);
		$this->assertSame( 'NO_KEY', Registry::activation_problem( $reg, false ), 'фискальная касса без ключа не активируется (решение 7)' );
		$reg->register_key_cipher = 'c';
		$this->assertNull( Registry::activation_problem( $reg, false ) );
		$this->assertSame( 'OFFER_NOT_ACCEPTED', Registry::activation_problem( $reg, true ) );
		$reg->status = 'PENDING';
		$this->assertSame( 'NOT_READY', Registry::activation_problem( $reg, false ) );
		$test = (object) array(
			'status'              => 'READY',
			'connected'           => 1,
			'registrar_id'        => 't',
			'environment'         => 'LOCAL',
			'register_key_cipher' => null,
		);
		$this->assertNull( Registry::activation_problem( $test, true ), 'тестовая касса — резерв всегда' );
	}

	public function test_cashier_and_address() {
		$this->assertSame( 'ТОВ "ТРЕЙДМІНІСТР"', Registry::cashier_name_for( array( 'keyKind' => 'seal', 'signerName' => 'Олена', 'companyShortName' => 'ТОВ "ТРЕЙДМІНІСТР"' ) ), 'печатка — компания' );
		$this->assertSame( 'Олена', Registry::cashier_name_for( array( 'keyKind' => 'personal', 'signerName' => 'Олена', 'companyShortName' => 'ТОВ' ) ) );
		$this->assertSame( 'Касир', Registry::cashier_name_for( array() ) );
		$this->assertSame( 128, mb_strlen( Registry::cashier_name_for( array( 'signerName' => str_repeat( 'я', 200 ) ) ) ) );
		$this->assertSame( 'Київ, вул. Хрещатик, 1', Registry::point_address_for( 'Київ, вул. Хрещатик, 1', 'United States', 'shop.ua' ) );
		$this->assertSame( 'shop.ua', Registry::point_address_for( '', 'United States', 'shop.ua' ), 'страна без номера — домен' );
		$this->assertSame( 'вул. Лесі, 5', Registry::point_address_for( null, 'вул. Лесі, 5', 'shop.ua' ) );
	}

	public function test_shift_state() {
		$this->assertSame( 'unknown', Shifts::state_of( array() ) );
		$this->assertSame( 'closed', Shifts::state_of( array( 'shift' => null ) ) );
		$this->assertSame( 'open', Shifts::state_of( array( 'shift' => array( 'status' => 'open' ) ) ) );
	}

	// ── Заявления ───────────────────────────────────────────────────────────

	public function test_wizard_validation_before_confirm() {
		$this->assertSame(
			array(
				'fullName' => 'required',
				'taxId'    => 'taxId',
				'phone'    => 'phone',
			),
			Wizard::validate(
				'notice',
				array(
					'fullName' => ' ',
					'taxId'    => '12345',
					'phone'    => 'abc',
				)
			)
		);
		$this->assertSame( array(), Wizard::validate( 'notice', array( 'fullName' => 'Олена', 'taxId' => 'АБ123456', 'phone' => '+380 (67) 123-45-67' ) ), 'паспорт серия+номер' );
		$this->assertSame( array( 'katottg' => 'katottg' ), Wizard::validate( 'point', array( 'name' => 'x', 'katottg' => 'UA123', 'street' => 'вул.', 'building' => '1' ) ) );
		$this->assertSame( array(), Wizard::validate( 'point', array( 'name' => 'x', 'katottg' => 'UA80000000000093317', 'street' => 'вул.', 'building' => '1' ) ) );
		$this->assertSame( array( 'tradePointId' => 'required' ), Wizard::validate( 'register', array() ) );
	}

	public function test_form_backoff_and_adopt() {
		$this->assertSame( array( 60, 300, 900, 900 ), array_map( array( Wizard::class, 'backoff' ), array( 1, 2, 3, 9 ) ) );
		$e = new KasaException( 409, 'TRADE_POINT_EXISTS', 'x', 'fix', array( 'tradePointId' => 'tp-1' ) );
		$this->assertSame( 'tp-1', Wizard::adopt_id( $e, 'tradePointId' ) );
		$this->assertNull( Wizard::adopt_id( $e, 'fiscalNumber' ) );
	}

	// ── Налоговые группы ─────────────────

	public function test_connect_groups_keep_vat_choice_for_retry() {
		$vat  = json_decode( wp_json_encode( Registry::VAT_GROUPS ), true );
		$kasa = array(
			array(
				'letter' => 'В',
				'name'   => 'ПДВ 7%',
				'type'   => 0,
				'prc'    => '7.00',
			),
		);
		// First attempt: the owner's choice.
		$this->assertSame( Registry::VAT_GROUPS, Registry::groups_for( array(), true ) );
		$this->assertSame( Registry::NON_VAT_GROUPS, Registry::groups_for( array(), false ) );
		// Automatic retry keeps the groups saved at the failed attempt (a VAT payer stays one).
		$this->assertSame( $vat, Registry::groups_for( $vat, null ) );
		// A new manual choice replaces a saved preset, but not groups from Kasa.
		$this->assertSame( Registry::NON_VAT_GROUPS, Registry::groups_for( $vat, false ) );
		$this->assertSame( $kasa, Registry::groups_for( $kasa, true ) );
		$this->assertSame( $kasa, Registry::groups_for( $kasa, null ) );
	}

	public function test_tax_groups_compose() {
		$b = TaxGroups::preset( 'p2' )[0];
		$d = array( 'letter' => 'Д', 'name' => 'Акциз', 'type' => 1, 'prc' => '5.00' );
		$this->assertSame( array( $b ), TaxGroups::compose( array( $d, $b ), array( 'Б' ), array() ), 'прибранная группа' );
		$this->assertSame( array( $b, TaxGroups::preset( 'p1' )[0] ), TaxGroups::compose( array( $b ), array( 'Б' ), array( 'p1', 'p2' ) ), 'буква занята — пресет не добавляется' );
		$this->assertNotContains( 'p2', TaxGroups::available( array( $b ) ) );
		$this->assertNotContains( 'p3', TaxGroups::available( array( $d ) ), 'буква Д занята' );
		$this->assertArrayNotHasKey( 'p8', TaxGroups::PRESETS );
		$k1 = TaxGroups::idempotency_key( '4000000001', array( $b ) );
		$this->assertSame( $k1, TaxGroups::idempotency_key( '4000000001', array( $b ) ), 'двойной клик — та же команда' );
		$this->assertNotSame( $k1, TaxGroups::idempotency_key( '4000000001', array( $b, $d ) ) );
		$this->assertLessThanOrEqual( 128, strlen( $k1 ) );
	}

	// ── Доступ бухгалтера ──────────────────────────────

	public function test_reader_request_and_bounds() {
		$r = Access::request();
		$this->assertSame( array( 'role' => 'auditor', 'name' => 'MasterKit облік ФОП (читання)', 'scopes' => array( 'receipts:read', 'registrars:read' ), 'expiresInDays' => 365, 'label' => 'smb' ), $r );
		foreach ( $r['scopes'] as $s ) {
			$this->assertStringEndsWith( ':read', $s );
		}
		$this->assertSame( 30, Access::remind_days() );
		$GLOBALS['mk_filters'] = array( 'masterkasa_reader_key_days' => 180, 'masterkasa_reader_remind_days' => 14 );
		$this->assertSame( array( 180, 14 ), array( Access::days(), Access::remind_days() ) );
		$GLOBALS['mk_filters'] = array( 'masterkasa_reader_key_days' => 99999, 'masterkasa_reader_remind_days' => 'abc' );
		$this->assertSame( array( 365, 30 ), array( Access::days(), Access::remind_days() ), 'мусор не принимается' );
	}

	public function test_reader_view() {
		$now  = time();
		$row  = (object) array(
			'tenant_id'             => 't',
			'setup_status'          => 'READY',
			'reader_key_id'         => null,
			'reader_key_issued_at'  => null,
			'reader_key_expires_at' => null,
		);
		$this->assertSame( 'none', Access::view( $row, $now )['state'] );
		$this->assertTrue( Access::view( $row, $now )['ready'] );
		$row->reader_key_id         = 'k';
		$row->reader_key_expires_at = gmdate( 'Y-m-d H:i:s', $now + 300 * 86400 );
		$this->assertSame( 'active', Access::view( $row, $now )['state'] );
		$row->reader_key_expires_at = gmdate( 'Y-m-d H:i:s', $now + 10 * 86400 );
		$this->assertSame( 'expiring', Access::view( $row, $now )['state'] );
		$row->reader_key_expires_at = gmdate( 'Y-m-d H:i:s', $now - 60 );
		$this->assertSame( 'expired', Access::view( $row, $now )['state'] );
		$this->assertFalse( Access::view( null, $now )['ready'], 'не подключено — кнопка не работает' );
	}

	// ── КАТОТТГ ────────────────────────────────────────

	public function test_katottg_path() {
		$a = array( 'name' => 'Іванівка', 'region' => 'Одеська', 'district' => 'Березівський', 'community' => 'Іванівська' );
		$b = array( 'name' => 'Іванівка', 'region' => 'Херсонська', 'district' => 'Генічеський', 'community' => 'Іванівська' );
		$this->assertSame( 'Одеська · Березівський · Іванівська', Katottg::path( $a ) );
		$this->assertNotSame( Katottg::path( $a ), Katottg::path( $b ), 'однофамильные сёла различаются областью' );
		$this->assertSame( '', Katottg::path( array( 'name' => 'Київ', 'region' => 'Київ' ) ), 'без повтора имени' );
		$this->assertSame( array( 'hits' => array() ), Katottg::search( 'К' ), 'один символ — без запроса' );
	}

	// ── Письма ──────────────────────────────────────────────

	public function test_mail_subject_without_newlines() {
		$this->assertTrue( Outbox::valid_subject( 'MasterKasa: податкова прийняла заяву — 1-ПРРО: каса' ) );
		$this->assertFalse( Outbox::valid_subject( "MasterKasa\r\nBcc: x@y" ), 'перенос в теме — отказ' );
		$this->assertFalse( Outbox::valid_subject( "a\nb" ) );
		$this->assertFalse( Outbox::valid_subject( ' ' ) );
	}
}
