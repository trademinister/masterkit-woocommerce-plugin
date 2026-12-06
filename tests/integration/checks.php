<?php
/**
 * Интеграционные проверки на стенде: wp eval-file wp-content/masterkasa-tests/checks.php <шаг>.
 * Запускает bin/integration.sh. Любая неудача — WP_CLI::error() и выход 1.
 *
 * @package MasterKasa
 */

use MasterKasa\Install\Installer;
use MasterKasa\Install\Options;
use MasterKasa\Install\Schema;

// phpcs:disable

$step = isset( $args[0] ) ? $args[0] : '';

// После uninstall плагин не активен и его автозагрузчик не подключён.
if ( ! class_exists( Schema::class ) ) {
	foreach ( array( 'Enums', 'Schema', 'Options' ) as $mk_class ) {
		require_once WP_PLUGIN_DIR . '/masterkasa/src/Install/' . $mk_class . '.php';
	}
}

/**
 * Проверка условия.
 *
 * @param bool   $ok   Условие.
 * @param string $what Что проверяем.
 */
function mk_assert( $ok, $what ) {
	if ( ! $ok ) {
		WP_CLI::error( 'FAIL: ' . $what );
	}
	WP_CLI::log( 'ok   ' . $what );
}

/** Таблицы плагина, которые есть в базе. */
function mk_existing_tables() {
	global $wpdb;
	return $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . Schema::PREFIX ) . '%' ) );
}

// Проверки не ходят ни в Kasa, ни куда-либо ещё: любой внешний HTTP — ошибка.
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		return new WP_Error( 'masterkasa_integration_offline', 'blocked: ' . $url );
	},
	1,
	3
);

global $wpdb;
$t = static function ( $name ) use ( $wpdb ) {
	return Schema::table_name( $wpdb->prefix, $name );
};

switch ( $step ) {
	case 'install':
		$tables = mk_existing_tables();
		mk_assert( 11 === count( $tables ), '11 таблиц, найдено ' . count( $tables ) );
		foreach ( Schema::sql( $wpdb->prefix, '' ) as $name => $sql ) {
			preg_match_all( '/^(`?)([a-z_]+)\1 (?:bigint|int|tinyint|varchar|char|text|longtext|datetime|date)\b/m', $sql, $m );
			$actual = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $t( $name ) ) );
			mk_assert( $m[2] === $actual, "колонки $name совпадают со Schema" );
			preg_match_all( '/^(?:UNIQUE )?KEY ([a-z_]+) /m', $sql, $k );
			$indexes  = array_values( array_unique( $wpdb->get_col( $wpdb->prepare( 'SHOW INDEX FROM %i', $t( $name ) ), 2 ) ) );
			$expected = array_merge( array( 'PRIMARY' ), $k[1] );
			sort( $expected );
			sort( $indexes );
			mk_assert( $expected === $indexes, "индексы $name совпадают со Schema" );
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, hook_token, setup_status FROM %i', $t( 'connection' ) ) );
		mk_assert( 1 === count( $rows ) && '1' === (string) $rows[0]->id, 'одна строка connection с id = 1' );
		mk_assert( 1 === preg_match( '/^[0-9a-f]{64}$/', $rows[0]->hook_token ), 'hook_token — 64 hex' );
		mk_assert( 'NONE' === $rows[0]->setup_status, 'setup_status = NONE' );
		mk_assert( MASTERKASA_DB_VERSION === get_option( Options::DB_VERSION ), 'версия схемы записана' );
		mk_assert( Options::default_settings() === get_option( Options::SETTINGS ), 'настройки по умолчанию' );
		$default = $wpdb->get_row( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $t( 'registers' ), 'default_tax_letter' ) );
		mk_assert( 'Б' === $default->Default, "DEFAULT 'Б' сохранён кириллицей" );
		$collation = $wpdb->get_var( $wpdb->prepare( 'SELECT TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $t( 'receipts' ) ) );
		mk_assert( 0 === strpos( (string) $collation, 'utf8mb4' ), 'кодировка utf8mb4 (' . $collation . ')' );
		break;

	case 'install_failure':
		// MySQL 8.4.10 не разбирал колонку manual без кавычек: CREATE payment_methods падал, а версия схемы
		// записывалась. Теперь при сбое версии нет, причина видна, повтор — не раньше чем через 5 минут.
		$pm = $t( 'payment_methods' );
		$wpdb->query( $wpdb->prepare( 'DR' . 'OP TABLE IF EXISTS %i', $pm ) );
		delete_option( Options::DB_VERSION );
		delete_option( Options::INSTALL_ERROR );
		$break = static function ( $q ) use ( $pm ) {
			return ( 0 === strpos( $q, 'CREATE TABLE ' . $pm . ' ' ) ) ? str_replace( '`manual` tinyint', 'manual manual tinyint', $q ) : $q;
		};
		add_filter( 'query', $break );
		Installer::install();
		$err = get_option( Options::INSTALL_ERROR );
		mk_assert( false === get_option( Options::DB_VERSION ), 'сбой CREATE: версия схемы не записана' );
		mk_assert( is_array( $err ) && array( $pm ) === $err['tables'] && '' !== (string) $err['error'], 'сбой CREATE: таблица и ошибка базы сохранены' );
		ob_start();
		wp_set_current_user( 1 );
		\MasterKasa\Plugin::notice_install_failed();
		$html = (string) ob_get_clean();
		mk_assert( false !== strpos( $html, 'notice-error' ) && false !== strpos( $html, $pm ), 'уведомление называет таблицу' );
		Installer::maybe_migrate();
		mk_assert( false === get_option( Options::DB_VERSION ), 'повтор не раньше чем через 5 минут' );
		remove_filter( 'query', $break );
		$err['at'] = time() - 301;
		update_option( Options::INSTALL_ERROR, $err, false );
		Installer::maybe_migrate();
		mk_assert( MASTERKASA_DB_VERSION === get_option( Options::DB_VERSION ) && false === get_option( Options::INSTALL_ERROR ), 'через 5 минут: таблица создана, версия записана, ошибка снята' );
		mk_assert( 1 === count( $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $pm ) ) ), 'payment_methods на месте' );
		break;

	case 'uktzed_csv':
		// Выгрузка кодов → правка в таблице (Excel срезал ведущий ноль) → штатный импорт WooCommerce с обновлением.
		$simple = new WC_Product_Simple();
		$simple->set_name( 'CSV простий' );
		$simple->set_regular_price( '10' );
		$simple->save();
		$var = new WC_Product_Variable();
		$var->set_name( 'CSV варіативний' );
		$var->save();
		$child = new WC_Product_Variation();
		$child->set_parent_id( $var->get_id() );
		$child->set_regular_price( '12' );
		$child->save();
		$labels = \MasterKasa\Product\Fields::csv_columns( array() );
		$file   = get_temp_dir() . 'mk-uktzed-' . wp_generate_password( 8, false ) . '.csv'; // Импортёр WooCommerce принимает только .csv/.txt.
		$fh     = fopen( $file, 'w' );
		fwrite( $fh, "\xEF\xBB\xBF" );
		fputcsv( $fh, array( 'ID', 'Type', 'SKU', 'Name', 'Parent', $labels['masterkasa_uktzed'] ), ',', '"', '' );
		fputcsv( $fh, array( $simple->get_id(), 'simple', '', 'CSV простий', '', '402211100' ), ',', '"', '' );
		fputcsv( $fh, array( $child->get_id(), 'variation', '', 'CSV варіативний', 'id:' . $var->get_id(), '2402209000' ), ',', '"', '' );
		fclose( $fh );
		include_once WC_ABSPATH . 'includes/import/class-wc-product-csv-importer.php';
		$importer = new WC_Product_CSV_Importer(
			$file,
			array(
				'update_existing'  => true,
				'parse'            => true,
				'prevent_timeouts' => false,
				'mapping'          => array(
					'from' => array( 'ID', 'Type', 'SKU', 'Name', 'Parent', $labels['masterkasa_uktzed'] ),
					'to'   => array( 'id', 'type', 'sku', 'name', 'parent_id', 'masterkasa_uktzed' ),
				),
			)
		);
		$res = $importer->import();
		unlink( $file );
		mk_assert( 2 === count( $res['updated'] ) && ! $res['failed'], 'импорт обновил 2 строки: ' . wp_json_encode( array_map( 'count', $res ) ) );
		mk_assert( '0402211100' === wc_get_product( $simple->get_id() )->get_meta( '_masterkasa_uktzed' ), 'ведущий ноль, срезанный таблицей, вернулся' );
		mk_assert( '2402209000' === wc_get_product( $child->get_id() )->get_meta( '_masterkasa_uktzed' ), 'вариация — своим кодом' );
		mk_assert( '10' === wc_get_product( $simple->get_id() )->get_regular_price(), 'колонок цены в файле нет — цена не изменилась' );
		$simple->delete( true );
		$child->delete( true );
		$var->delete( true );
		break;

	case 'idempotent':
		$changes = Installer::apply_schema();
		mk_assert( array() === $changes, 'повторный dbDelta без изменений' . ( $changes ? ': ' . implode( '; ', $changes ) : '' ) );
		break;

	case 'reactivate':
		$token            = $wpdb->get_var( $wpdb->prepare( 'SELECT hook_token FROM %i WHERE id = 1', $t( 'connection' ) ) );
		$settings         = get_option( Options::SETTINGS );
		$settings['mode'] = 'AUTO';
		update_option( Options::SETTINGS, $settings );
		deactivate_plugins( 'masterkasa/masterkasa.php' );
		$result = activate_plugin( 'masterkasa/masterkasa.php' );
		mk_assert( null === $result, 'повторная активация без ошибки' );
		mk_assert( 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $t( 'connection' ) ) ), 'строка connection не задвоилась' );
		mk_assert( $token === $wpdb->get_var( $wpdb->prepare( 'SELECT hook_token FROM %i WHERE id = 1', $t( 'connection' ) ) ), 'hook_token не перезаписан' );
		mk_assert( 'AUTO' === get_option( Options::SETTINGS )['mode'], 'изменённая настройка не перезаписана' );
		$settings['mode'] = 'MANUAL';
		update_option( Options::SETTINGS, $settings );
		break;

	case 'hpos':
		update_option( 'woocommerce_custom_orders_table_enabled', 'yes' );
		mk_assert( \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled(), 'HPOS включён' );
		$features = wc_get_container()->get( \Automattic\WooCommerce\Internal\Features\FeaturesController::class );
		foreach ( array( 'custom_order_tables', 'cart_checkout_blocks' ) as $feature ) {
			$plugins = $features->get_compatible_plugins_for_feature( $feature, true );
			mk_assert( in_array( 'masterkasa/masterkasa.php', $plugins['compatible'], true ), "совместимость $feature объявлена" );
			mk_assert( ! in_array( 'masterkasa/masterkasa.php', $plugins['incompatible'], true ), "нет несовместимости $feature" );
		}
		break;

	case 'seed':
		$now = gmdate( 'Y-m-d H:i:s' );
		$wpdb->update( $t( 'connection' ), array( 'admin_api_key_cipher' => 'test-cipher', 'tenant_id' => 'test-tenant' ), array( 'id' => 1 ) );
		$wpdb->insert( $t( 'registers' ), array( 'fiscal_number' => '4000000001', 'local_number' => '1', 'name' => 'Тест', 'environment' => 'LOCAL', 'source' => 'APP', 'tax_groups' => '[]', 'default_tax_letter' => 'Б', 'register_key_cipher' => 'test-cipher', 'created_at' => $now, 'updated_at' => $now ) );
		$wpdb->insert( $t( 'receipts' ), array( 'receipt_id' => '00000000-0000-5000-8000-000000000001', 'type' => 'SALE', 'order_id' => 1, 'trigger_source' => 'manual', 'created_at' => $now, 'updated_at' => $now ) );
		set_transient( Options::CONNECT_TRANSIENT_PREFIX . '1', array( 'state' => 'x' ), 900 );
		mk_assert( '' === $wpdb->last_error, 'тестовые данные записаны' );
		update_option( Options::OFFER, array( 'offer' => array( 'acceptRequired' => false ), 'fetched_at' => time() ) );
		add_option( Options::LOCK_TRANSIENT_PREFIX . 'setup', (string) ( time() + 60 ), '', false );
		set_transient( Options::WEBHOOK_SEEN_PREFIX . 'x', 1, 60 );
		break;

	case 'after_uninstall_default':
		mk_assert( 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $t( 'connection' ) ) ), 'connection стёрт' );
		mk_assert( null === $wpdb->get_var( $wpdb->prepare( 'SELECT register_key_cipher FROM %i LIMIT 1', $t( 'registers' ) ) ), 'ключи касс стёрты' );
		mk_assert( 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $t( 'receipts' ) ) ), 'чеки остались' );
		mk_assert( 11 === count( mk_existing_tables() ), 'таблицы остались' );
		mk_assert( false !== get_option( Options::SETTINGS ), 'настройки остались' );
		mk_assert( false === get_transient( Options::CONNECT_TRANSIENT_PREFIX . '1' ), 'transient подключения стёрт' );
		mk_assert( false === get_option( Options::OFFER ), 'опция оферты удалена' );
		mk_assert( false === get_option( Options::LOCK_TRANSIENT_PREFIX . 'setup' ), 'блокировка удалена' );
		mk_assert( false === get_transient( Options::WEBHOOK_SEEN_PREFIX . 'x' ), 'transient вебхука удалён' );
		break;

	case 'set_delete_flag':
		$settings                             = get_option( Options::SETTINGS );
		$settings['delete_data_on_uninstall'] = true;
		update_option( Options::SETTINGS, $settings );
		mk_assert( true === get_option( Options::SETTINGS )['delete_data_on_uninstall'], 'флаг удаления включён' );
		break;

	case 'after_uninstall_full':
		mk_assert( array() === mk_existing_tables(), 'все таблицы удалены' );
		foreach ( Options::all() as $option ) {
			mk_assert( false === get_option( $option ), "опция $option удалена" );
		}
		break;

	case 'rest_routes':
		// Маршрут вебхука есть и при «простых» постоянных ссылках, и при «красивых»; адрес — через rest_url().
		$token = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT hook_token FROM %i WHERE id = 1', $t( 'connection' ) ) );
		foreach ( array( '', '/%postname%/' ) as $structure ) {
			update_option( 'permalink_structure', $structure );
			$url = \MasterKasa\Webhook::url();
			mk_assert( ( '' === $structure ) === ( false !== strpos( $url, 'rest_route=' ) ), 'адрес вебхука при структуре «' . $structure . '»: ' . $url );
			$req = new WP_REST_Request( 'POST', '/masterkasa/v1/kasa/' . $token );
			$req->set_body( '{}' );
			$res = rest_do_request( $req );
			mk_assert( 401 === $res->get_status(), 'маршрут вебхука есть, без подписи — 401 (получено ' . $res->get_status() . ')' );
		}
		update_option( 'permalink_structure', '' );
		$res = rest_do_request( new WP_REST_Request( 'POST', '/masterkasa/v1/kasa/' . str_repeat( '0', 64 ) ) );
		mk_assert( 401 === $res->get_status(), 'чужой токен — 401' );
		break;

	case 'webhook_secret':
		// Известный секрет для проверки подписи настоящим HTTP-запросом (bin/integration.sh).
		$wpdb->update( $t( 'connection' ), array( 'kasa_webhook_secret_cipher' => \MasterKasa\Crypto::encrypt( 'whsec_integration' ), 'kasa_webhook_id' => '00000000-0000-4000-8000-000000000001' ), array( 'id' => 1 ) );
		WP_CLI::log( 'TOKEN=' . $wpdb->get_var( $wpdb->prepare( 'SELECT hook_token FROM %i WHERE id = 1', $t( 'connection' ) ) ) );
		break;

	case 'webhook_queued':
		$ids = as_get_scheduled_actions( array( 'hook' => 'masterkasa_webhook_event', 'group' => Options::AS_GROUP, 'status' => 'pending' ), 'ids' );
		mk_assert( 1 === count( $ids ), 'событие поставлено в очередь один раз (дубликат eventId отброшен), задач: ' . count( $ids ) );
		as_unschedule_all_actions( 'masterkasa_webhook_event' );
		// Задача AS выполняет событие один раз: подписчики висят на другом хуке (в 0.3–0.7 имена
		// совпадали, и process() вызывал себя бесконечно).
		$seen  = array();
		$probe = static function ( $type ) use ( &$seen ) {
			$seen[] = $type;
		};
		add_action( 'masterkasa_webhook_received', $probe, 10, 1 );
		$calls = 0;
		$count = static function () use ( &$calls ) {
			++$calls;
		};
		add_action( 'masterkasa_webhook_event', $count, 9 );
		do_action( 'masterkasa_webhook_event', array( 'type' => 'document.registered' ) );
		remove_action( 'masterkasa_webhook_event', $count, 9 );
		remove_action( 'masterkasa_webhook_received', $probe, 10 );
		mk_assert( 1 === $calls && array( 'document.registered' ) === $seen, 'задача вебхука выполнилась один раз, подписчик получил тип: ' . $calls . ' ' . implode( ',', $seen ) );
		$wpdb->update( $t( 'connection' ), array( 'kasa_webhook_secret_cipher' => null, 'kasa_webhook_id' => null ), array( 'id' => 1 ) );
		break;

	case 'register_retry':
		// A VAT payer's register: the first connect fails with a retryable error, the automatic retry
		// (Jobs every 60 s) must send the same VAT groups, not the non-VAT preset.
		$wpdb->update( $t( 'connection' ), array( 'admin_api_key_cipher' => \MasterKasa\Crypto::encrypt( 'frp_test_00000000_' . str_repeat( '0', 48 ) ), 'site_url' => \MasterKasa\Connection::current_site_url(), 'setup_status' => 'READY' ), array( 'id' => 1 ) );
		$now = current_time( 'mysql', true );
		$wpdb->insert( $t( 'registers' ), array( 'fiscal_number' => '4000000077', 'local_number' => '7', 'name' => 'Тест ПДВ', 'environment' => 'PRODUCTION', 'source' => 'CABINET', 'tax_groups' => '[]', 'default_tax_letter' => 'Б', 'created_at' => $now, 'updated_at' => $now ) );
		$rid   = (int) $wpdb->insert_id;
		$sent  = array();
		$reply = 503;
		$fake  = static function ( $pre, $args, $url ) use ( &$sent, &$reply ) {
			$path = (string) wp_parse_url( (string) $url, PHP_URL_PATH );
			if ( 'POST' === $args['method'] && '/v1/registrars' === $path ) {
				$sent[] = json_decode( (string) $args['body'], true );
				$body   = 200 === $reply ? array( 'registrarId' => 'reg-77' ) : array( 'code' => 'DPS_UNAVAILABLE', 'message' => 'x' );
			} elseif ( false !== strpos( $path, '/v1/registrars/' ) ) {
				$body = array( 'taxGroups' => null );
			} else {
				return $pre;
			}
			$code = 'POST' === $args['method'] ? $reply : 200;
			return array( 'headers' => array( 'content-type' => 'application/json' ), 'body' => wp_json_encode( $body ), 'response' => array( 'code' => $code, 'message' => 'x' ), 'cookies' => array(), 'filename' => null );
		};
		add_filter( 'pre_http_request', $fake, 2, 3 );
		try {
			\MasterKasa\Registers\Registry::connect( $rid, 'cred-77', true );
			mk_assert( false, 'первая попытка должна упасть' );
		} catch ( \MasterKasa\Kasa\KasaException $e ) {
			mk_assert( 'DPS_UNAVAILABLE' === $e->error_code, 'первая попытка: отказ Kasa ' . $e->error_code );
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $t( 'registers' ), $rid ) );
		mk_assert( null !== $row->connect_retry_at && 0 === (int) $row->connected, 'повтор запланирован' );
		$wpdb->update( $t( 'registers' ), array( 'connect_retry_at' => gmdate( 'Y-m-d H:i:s', time() - 1 ) ), array( 'id' => $rid ) );
		$reply = 200;
		mk_assert( 1 === \MasterKasa\Registers\Registry::retry_connections(), 'автоповтор взял кассу' );
		remove_filter( 'pre_http_request', $fake, 2 );
		$rates = static function ( $body ) {
			return array_column( isset( $body['taxGroups'] ) ? $body['taxGroups'] : array(), 'prc' );
		};
		mk_assert( 2 === count( $sent ) && array( '20.00', '0.00' ) === $rates( $sent[0] ) && $rates( $sent[0] ) === $rates( $sent[1] ), 'автоповтор отправил те же группы с ПДВ 20% (' . implode( ',', $sent ? $rates( end( $sent ) ) : array() ) . ')' );
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $t( 'registers' ), $rid ) );
		mk_assert( 1 === (int) $row->connected && false !== strpos( (string) $row->tax_groups, '20.00' ), 'касса подключена с группами ПДВ' );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $t( 'registers' ) ) );
		$wpdb->update( $t( 'connection' ), array( 'admin_api_key_cipher' => null, 'site_url' => null, 'setup_status' => 'NONE' ), array( 'id' => 1 ) );
		break;

	case 'mail':
		// Очередь писем: паузы 1, 5, 30, 120, 720 мин, 6 попыток, mail.failed.
		$mk_clear = static function () use ( $wpdb, $t ) {
			$wpdb->query( $wpdb->prepare( 'DE' . 'LETE FROM %i', $t( 'mail' ) ) );
		};
		$mk_clear();
		mk_assert( \MasterKasa\Mail\Outbox::enqueue( 'integration', str_repeat( 'Т', 250 ), str_repeat( 'x', 25000 ), 'integration-mail' ), 'письмо поставлено' );
		mk_assert( ! \MasterKasa\Mail\Outbox::enqueue( 'integration', 'Тема', 'Текст', 'integration-mail' ), 'тот же ключ — второй раз не ставится' );
		$m = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE dedupe_key = %s', $t( 'mail' ), 'integration-mail' ) );
		mk_assert( 200 === mb_strlen( $m->subject ) && 20000 === strlen( $m->body ), 'тема до 200 символов, тело до 20 000' );
		$fail = static function () {
			return false;
		};
		add_filter( 'pre_wp_mail', $fail );
		foreach ( array( 1, 5, 30, 120, 720 ) as $n => $minutes ) {
			$wpdb->update( $t( 'mail' ), array( 'next_attempt_at' => gmdate( 'Y-m-d H:i:s', time() - 1 ) ), array( 'id' => $m->id ) );
			$before = time();
			\MasterKasa\Mail\Outbox::send_due();
			$m    = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $t( 'mail' ), $m->id ) );
			$wait = strtotime( $m->next_attempt_at . ' UTC' ) - $before;
			mk_assert( 'PENDING' === $m->status && (int) $m->attempts === $n + 1 && abs( $wait - $minutes * 60 ) <= 5, "попытка {$m->attempts}: повтор через {$minutes} мин" );
		}
		$wpdb->update( $t( 'mail' ), array( 'next_attempt_at' => gmdate( 'Y-m-d H:i:s', time() - 1 ) ), array( 'id' => $m->id ) );
		\MasterKasa\Mail\Outbox::send_due();
		$m      = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $t( 'mail' ), $m->id ) );
		$failed = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE event = %s', $t( 'events' ), 'mail.failed' ) );
		mk_assert( 'FAILED' === $m->status && 6 === (int) $m->attempts && null === $m->next_attempt_at && $failed >= 1, '6-я неудача: FAILED, событие mail.failed' );
		remove_filter( 'pre_wp_mail', $fail );
		$mk_clear();
		break;

	case 'access_lost':
		$wpdb->update( $t( 'connection' ), array( 'admin_api_key_cipher' => \MasterKasa\Crypto::encrypt( 'frp_test_00000000_' . str_repeat( '0', 48 ) ), 'site_url' => \MasterKasa\Connection::current_site_url(), 'setup_status' => 'READY' ), array( 'id' => 1 ) );
		mk_assert( \MasterKasa\Connection::background_allowed(), 'подключено и адрес совпадает — фоновые вызовы разрешены' );
		do_action( 'masterkasa_access_lost', new \MasterKasa\Kasa\KasaException( 403, 'SOURCE_NOT_ALLOWED', 'x' ) );
		mk_assert( 'ACCESS_LOST' === \MasterKasa\Connection::get()->setup_status, 'SOURCE_NOT_ALLOWED → ACCESS_LOST' );
		mk_assert( ! \MasterKasa\Connection::background_allowed(), 'после потери доступа фоновые вызовы запрещены' );
		$wpdb->update( $t( 'connection' ), array( 'setup_status' => 'READY', 'site_url' => 'https://old.example' ), array( 'id' => 1 ) );
		mk_assert( ! \MasterKasa\Connection::background_allowed(), 'адрес не совпадает — фоновые вызовы запрещены' );
		mk_assert( 'SITE_URL_CHANGED' === \MasterKasa\Connection::get()->setup_status, 'несовпадение адреса → SITE_URL_CHANGED' );
		// Адрес вернули: экран снимает остановку сразу, без фоновой задачи (стадия 10).
		$wpdb->update( $t( 'connection' ), array( 'site_url' => \MasterKasa\Connection::current_site_url() ), array( 'id' => 1 ) );
		$state = \MasterKasa\Admin\Banners::state();
		mk_assert( 'SITE_URL_CHANGED' !== $state['status'] && 'SITE_URL_CHANGED' !== \MasterKasa\Connection::get()->setup_status, 'адрес снова совпал — экран не показывает «адрес изменён»' );
		\MasterKasa\Connection::wipe_local( 'integration' );
		$row = \MasterKasa\Connection::get();
		mk_assert( null === $row->admin_api_key_cipher && 'NONE' === $row->setup_status, 'локальное отключение стёрло ключ' );
		$wpdb->update( $t( 'connection' ), array( 'site_url' => null ), array( 'id' => 1 ) );
		break;

	case 'billing_with':
		// Сборка с модулем: вкладка, подписка вебхука, кэш создаётся только после обновления у подключённого сайта.
		mk_assert( class_exists( '\MasterKasa\Billing\Module', false ), 'модуль Billing подключён' );
		mk_assert( isset( \MasterKasa\Admin\Page::tabs()['balance'] ), 'вкладка «Баланс» есть' );
		$events = (array) apply_filters( 'masterkasa_webhook_events', \MasterKasa\Webhook::EVENTS );
		mk_assert( in_array( 'billing.payment_recorded', $events, true ), 'вебхук подписан на billing.payment_recorded' );
		delete_option( 'masterkasa_billing_cache' );
		\MasterKasa\Connection::wipe_local( 'integration' );
		\MasterKasa\Billing\Cache::refresh_quietly();
		\MasterKasa\Billing\Cache::ensure_recurring();
		mk_assert( false === get_option( 'masterkasa_billing_cache' ), 'без подключения опция кэша не создаётся' );
		$wpdb->update( $t( 'connection' ), array( 'admin_api_key_cipher' => \MasterKasa\Crypto::encrypt( 'frp_test_00000000_' . str_repeat( '0', 48 ) ), 'site_url' => \MasterKasa\Connection::current_site_url(), 'setup_status' => 'READY' ), array( 'id' => 1 ) );
		$canned = array(
			'/v1/billing'          => array( 'balance' => '12.00', 'currency' => 'UAH', 'period' => null, 'nextOperationPrice' => '1.00', 'plan' => array( 'tiers' => array( array( 'from' => 1, 'upTo' => null, 'unitPrice' => '1.00', 'blockPrice' => null ) ) ), 'lowBalance' => array( 'threshold' => '50.00', 'below' => true, 'notifiedAt' => null ), 'offer' => null ),
			'/v1/billing/ledger'   => array( 'entries' => array( array( 'seq' => '1', 'type' => 'payment', 'amount' => '12.00', 'balanceAfter' => '12.00', 'createdAt' => gmdate( 'c' ) ) ), 'nextCursor' => null ),
			'/v1/billing/periods'  => array( 'periods' => array() ),
			'/v1/billing/invoices' => array( 'invoices' => array() ),
		);
		$fake = static function ( $pre, $args, $url ) use ( $canned ) {
			$path = (string) wp_parse_url( $url, PHP_URL_PATH );
			if ( isset( $canned[ $path ] ) ) {
				return array( 'headers' => array( 'content-type' => 'application/json' ), 'body' => wp_json_encode( $canned[ $path ] ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
			}
			return $pre;
		};
		add_filter( 'pre_http_request', $fake, 2, 3 );
		\MasterKasa\Billing\Cache::refresh_quietly();
		remove_filter( 'pre_http_request', $fake, 2 );
		$cache = get_option( 'masterkasa_billing_cache' );
		mk_assert( is_array( $cache ) && '12.00' === $cache['overview']['balance'] && '1' === $cache['cursor'], 'подключённый сайт: кэш создан, курсор журнала сохранён' );
		mk_assert( 'no' === $wpdb->get_var( $wpdb->prepare( 'SELECT autoload FROM %i WHERE option_name = %s', $wpdb->options, 'masterkasa_billing_cache' ) ) || 'off' === $wpdb->get_var( $wpdb->prepare( 'SELECT autoload FROM %i WHERE option_name = %s', $wpdb->options, 'masterkasa_billing_cache' ) ), 'кэш без autoload' );
		mk_assert( 'low_balance' === \MasterKasa\Admin\Banners::pick( \MasterKasa\Admin\Banners::state() ) || null !== \MasterKasa\Admin\Banners::pick( \MasterKasa\Admin\Banners::state() ), 'банер выбирается без ошибок' );
		ob_start();
		\MasterKasa\Billing\Tab::render();
		$html = (string) ob_get_clean();
		mk_assert( false !== strpos( $html, 'masterkasa-kpi' ) && false !== strpos( $html, 'masterkasa-tiers' ), 'экран «Баланс» из кэша без Kasa' );
		set_transient( \MasterKasa\Billing\Rest::QR_PREFIX . 'integration', '<svg/>', 60 );
		\MasterKasa\Connection::wipe_local( 'integration' );
		mk_assert( false === get_option( 'masterkasa_billing_cache' ) && false === get_transient( \MasterKasa\Billing\Rest::QR_PREFIX . 'integration' ), 'отключение стёрло кэш баланса и QR счетов прежней организации' );
		$wpdb->update( $t( 'connection' ), array( 'site_url' => null ), array( 'id' => 1 ) );
		break;

	case 'billing_without':
		// Как сборка без src/Billing/: mu-plugin стенда выключает модуль фильтром masterkasa_load_module.
		mk_assert( ! class_exists( '\MasterKasa\Billing\Module', false ), 'модуль не загружен' );
		mk_assert( ! isset( \MasterKasa\Admin\Page::tabs()['balance'] ), 'вкладки «Баланс» нет' );
		$events = (array) apply_filters( 'masterkasa_webhook_events', \MasterKasa\Webhook::EVENTS );
		mk_assert( ! in_array( 'billing.payment_recorded', $events, true ), 'вебхук без billing.*' );
		mk_assert( ! isset( \MasterKasa\Admin\Guide::steps()['balance'] ), 'шага «Поповніть баланс» нет' );
		mk_assert( ! isset( \MasterKasa\Admin\Tabs\Help::sections()['balance'] ), 'раздела справки о балансе нет' );
		$wpdb->update( $t( 'connection' ), array( 'admin_api_key_cipher' => \MasterKasa\Crypto::encrypt( 'frp_test_00000000_' . str_repeat( '0', 48 ) ), 'site_url' => \MasterKasa\Connection::current_site_url(), 'setup_status' => 'READY' ), array( 'id' => 1 ) );
		ob_start();
		\MasterKasa\Admin\Tabs\Overview::render( false );
		$html = (string) ob_get_clean();
		mk_assert( false === strpos( $html, 'tab=balance' ) && false !== strpos( $html, 'masterkasa-kpi' ), '«Огляд» без KPI Kasa и ссылок на «Баланс»' );
		mk_assert( false === get_option( 'masterkasa_billing_cache' ), 'опции кэша нет' );
		\MasterKasa\Connection::wipe_local( 'integration' );
		$wpdb->update( $t( 'connection' ), array( 'site_url' => null ), array( 'id' => 1 ) );
		break;

	case 'payment_methods':
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $t( 'payment_methods' ) ) );
		$created = \MasterKasa\Settings\PaymentMethods::sync_installed();
		mk_assert( in_array( 'cod', $created, true ) && in_array( 'bacs', $created, true ) && in_array( 'cheque', $created, true ), 'шлюзы WC заведены: ' . implode( ',', $created ) );
		mk_assert( array() === \MasterKasa\Settings\PaymentMethods::sync_installed(), 'повторная синхронизация ничего не создаёт' );
		$cod = \MasterKasa\Settings\PaymentMethods::get( 'cod' );
		mk_assert( 'other_cashless' === $cod->means && 'ПЛАТІЖ NOVAPAY' === $cod->means_name && 'completed' === $cod->money_received && '0' === (string) $cod->fiscalize && '0' === (string) $cod->acknowledged, 'cod: NovaPay, при виконанні, вимкнений, новий' );
		mk_assert( null === \MasterKasa\Settings\PaymentMethods::get( 'bacs' )->card_channel, 'NULL, а не пустая строка' );
		\MasterKasa\Settings\PaymentMethods::save( array( 'cod' => array( 'fiscalize' => '1', 'means' => 'cash', 'money_received' => 'completed' ) ), 1 );
		$cod = \MasterKasa\Settings\PaymentMethods::get( 'cod' );
		mk_assert( '1' === (string) $cod->fiscalize && 'cash' === $cod->means && null === $cod->means_name && '1' === (string) $cod->acknowledged && '1' === (string) $cod->updated_by, 'сохранение: включён, готівка, просмотрен, кто' );
		$ev = \MasterKasa\Events::latest( 'payment_method.changed', 1 );
		mk_assert( $ev && false !== strpos( $ev[0]->payload, '"means":{"from":"other_cashless","to":"cash"}' ), 'журнал: ' . ( $ev ? $ev[0]->payload : '' ) );
		break;

	case 'product_fields':
		$p = new WC_Product_Variable();
		$p->set_name( 'Пиво' );
		$p->save();
		$v = new WC_Product_Variation();
		$v->set_parent_id( $p->get_id() );
		$v->save();
		// Сохранение карточки товара: те же хуки, что вызывает WC_Meta_Box_Product_Data::save.
		$_POST = array( '_masterkasa_uktzed' => '2203 00 01 00', '_masterkasa_excise_kind' => 'alcohol', '_masterkasa_receipt_name' => '' );
		do_action( 'woocommerce_admin_process_product_object', $p );
		$p->save();
		$p = wc_get_product( $p->get_id() );
		mk_assert( '2203000100' === $p->get_meta( '_masterkasa_uktzed' ), 'код товара сохранён без пробелов' );
		$_POST = array( '_masterkasa_uktzed' => array( 0 => '' ), '_masterkasa_excise_kind' => array( 0 => '' ), '_masterkasa_receipt_name' => array( 0 => '' ) );
		do_action( 'woocommerce_admin_process_variation_object', $v, 0 );
		$v->save();
		$item = \MasterKasa\Product\Fields::for_item( wc_get_product( $v->get_id() ) );
		mk_assert( '2203000100' === $item['uktzed'] && 'alcohol' === $item['goods_type'], 'вариация наследует код и вид товара' );
		// В админке класс уже загружен (WC_Admin), в WP-CLI — нет.
		include_once WC_ABSPATH . 'includes/admin/class-wc-admin-meta-boxes.php';
		$_POST = array( '_masterkasa_uktzed' => array( 0 => '22030' ), '_masterkasa_excise_kind' => array( 0 => 'tobacco' ), '_masterkasa_receipt_name' => array( 0 => 'Пиво 0,5' ) );
		do_action( 'woocommerce_admin_process_variation_object', $v, 0 );
		$v->save();
		$errors = WC_Admin_Meta_Boxes::$meta_box_errors;
		mk_assert( false !== strpos( implode( ' ', $errors ), '4, 6, 8' ), 'неверный код — ошибка WC_Admin_Meta_Boxes: ' . implode( ' ', $errors ) );
		WC_Admin_Meta_Boxes::$meta_box_errors = array();
		$item = \MasterKasa\Product\Fields::for_item( wc_get_product( $v->get_id() ) );
		mk_assert( '2203000100' === $item['uktzed'] && 'tobacco' === $item['goods_type'] && 'Пиво 0,5' === $item['receipt_name'], 'неверный код не сохранён, остальное — да' );
		$_POST = array();

		// CSV: экспорт содержит колонки и значения, импорт их читает.
		include_once WC_ABSPATH . 'includes/export/class-wc-product-csv-exporter.php';
		$exporter = new WC_Product_CSV_Exporter();
		$cols     = $exporter->get_column_names();
		mk_assert( isset( $cols['masterkasa_uktzed'], $cols['masterkasa_excise_kind'], $cols['masterkasa_receipt_name'] ), 'колонки экспорта' );
		$exporter->set_limit( 100000 ); // Страница по умолчанию — 50 товаров; на стенде их больше.
		$exporter->prepare_data_to_export();
		$found = false;
		$data = new ReflectionMethod( $exporter, 'get_data_to_export' ); // Защищённый метод экспортёра WC.
		$data->setAccessible( true );
		foreach ( $data->invoke( $exporter ) as $row ) {
			if ( (int) $row['id'] === $p->get_id() ) {
				$found = '2203000100' === $row['masterkasa_uktzed'] && 'alcohol' === $row['masterkasa_excise_kind'];
			}
		}
		mk_assert( $found, 'экспорт выдал значения товара' );
		$mapping = apply_filters( 'woocommerce_csv_product_import_mapping_default_columns', array() );
		mk_assert( 'masterkasa_uktzed' === ( $mapping[ $cols['masterkasa_uktzed'] ] ?? '' ), 'импорт сопоставляет колонку по заголовку экспорта' );
		$imp = new WC_Product_Simple();
		$imp = apply_filters( 'woocommerce_product_import_pre_insert_product_object', $imp, array( 'masterkasa_uktzed' => '0402 21', 'masterkasa_excise_kind' => 'FUEL', 'masterkasa_receipt_name' => 'Молоко' ) );
		mk_assert( '040221' === $imp->get_meta( '_masterkasa_uktzed' ) && 'fuel' === $imp->get_meta( '_masterkasa_excise_kind' ) && 'Молоко' === $imp->get_meta( '_masterkasa_receipt_name' ), 'импорт записал меты' );
		$imp = apply_filters( 'woocommerce_product_import_pre_insert_product_object', new WC_Product_Simple(), array( 'masterkasa_uktzed' => '12' ) );
		mk_assert( '' === $imp->get_meta( '_masterkasa_uktzed' ), 'импорт пропускает неверный код' );
		// 5 цифр — срезанный таблицей ведущий ноль (код УКТ ЗЕД — 4, 6, 8 или 10 цифр).
		$imp = apply_filters( 'woocommerce_product_import_pre_insert_product_object', new WC_Product_Simple(), array( 'masterkasa_uktzed' => '12345' ) );
		mk_assert( '012345' === $imp->get_meta( '_masterkasa_uktzed' ), 'импорт возвращает срезанный ведущий ноль' );
		$v->delete( true );
		$p->delete( true );
		break;

	case 'pipeline':
		// Подключение и тестовая касса без Kasa: ключи — заглушки, процессор не вызывается.
		$wpdb->update( $t( 'connection' ), array( 'admin_api_key_cipher' => \MasterKasa\Crypto::encrypt( 'frp_test_00000000_' . str_repeat( '0', 48 ) ), 'tenant_id' => 'tenant-integration', 'site_url' => \MasterKasa\Connection::current_site_url(), 'setup_status' => 'READY' ), array( 'id' => 1 ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $t( 'registers' ) ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $t( 'receipts' ) ) );
		$now = gmdate( 'Y-m-d H:i:s' );
		$wpdb->insert( $t( 'registers' ), array( 'registrar_id' => 'reg-1', 'fiscal_number' => '4000000099', 'local_number' => '1', 'name' => 'Тестова каса', 'environment' => 'LOCAL', 'source' => 'APP', 'status' => 'READY', 'tax_groups' => wp_json_encode( array( array( 'letter' => 'Б', 'name' => 'Без ПДВ', 'type' => 0, 'prc' => '0.00' ) ) ), 'default_tax_letter' => 'Б', 'register_key_cipher' => \MasterKasa\Crypto::encrypt( 'frp_test_11111111_' . str_repeat( '1', 48 ) ), 'created_at' => $now, 'updated_at' => $now ) );
		$settings                       = get_option( Options::SETTINGS );
		$settings['active_register_id'] = (int) $wpdb->insert_id;
		$settings['mode']               = 'AUTO';
		$settings['auto_trigger']       = 'PAID';
		update_option( Options::SETTINGS, $settings );
		\MasterKasa\Settings\PaymentMethods::sync_installed();
		\MasterKasa\Settings\PaymentMethods::save( array( 'cod' => array( 'fiscalize' => '1', 'means' => 'other_cashless', 'means_name' => 'ПЛАТІЖ NOVAPAY', 'money_received' => 'completed' ), 'bacs' => array( 'fiscalize' => '1', 'means' => 'account_transfer', 'money_received' => 'payment' ) ), 1 );
		$hpos = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		WP_CLI::log( '     хранилище заказов: ' . ( $hpos ? 'HPOS' : 'записи' ) );

		$product = new WC_Product_Simple();
		$product->set_name( 'Інтеграційний товар' );
		$product->set_regular_price( '100' );
		$product->update_meta_data( '_masterkasa_uktzed', '0402211100' );
		$product->save();

		// COD: «Обробляється» — деньги ещё не получены; «Виконано» — чек.
		$order = wc_create_order();
		$order->add_product( $product, 2 );
		$order->set_payment_method( 'cod' );
		$order->set_currency( 'UAH' );
		$order->set_billing_email( 'buyer@example.com' );
		$order->calculate_totals();
		$order->save();
		$order->update_status( 'processing' );
		mk_assert( as_has_scheduled_action( 'masterkasa_order', array( $order->get_id(), 'orders/paid' ), Options::AS_GROUP ), 'хук «Обробляється» поставил задачу masterkasa_order' );
		do_action( 'masterkasa_order', $order->get_id(), 'orders/paid' );
		$sale = \MasterKasa\Receipts\Repo::find( $order->get_id(), 'SALE' );
		mk_assert( $sale && 'SKIPPED' === $sale->status && 'NOT_PAID' === $sale->skip_reason, 'COD в «Обробляється»: NOT_PAID (' . ( $sale ? $sale->status . ' ' . $sale->skip_reason : 'нет строки' ) . ')' );
		$order->update_status( 'completed' );
		mk_assert( as_has_scheduled_action( 'masterkasa_order', array( $order->get_id(), 'orders/fulfilled' ), Options::AS_GROUP ), 'хук «Виконано» поставил задачу' );
		do_action( 'masterkasa_order', $order->get_id(), 'orders/paid' );
		do_action( 'masterkasa_order', $order->get_id(), 'orders/fulfilled' );
		$sale = \MasterKasa\Receipts\Repo::find( $order->get_id(), 'SALE' );
		mk_assert( $sale && 'PENDING' === $sale->status, 'COD в «Виконано»: строка PENDING' );
		$body = json_decode( $sale->payload, true );
		mk_assert( '200.00' === $body['payments'][0]['sum'] && 'other_cashless' === $body['payments'][0]['means'] && '0402211100' === $body['items'][0]['uktzed'], 'тело: сумма, засіб, УКТЗЕД' );
		mk_assert( 1 === count( \MasterKasa\Receipts\Repo::for_order( $order->get_id() ) ), 'дубль paid + fulfilled не создал вторую строку' );
		mk_assert( as_has_scheduled_action( 'masterkasa_process_receipt', array( (int) $sale->id ), Options::AS_GROUP ), 'шаг строки поставлен в очередь' );
		$same = \MasterKasa\Receipts\Ids::receipt_id_for( 'tenant-integration', (string) $order->get_id(), 'wc-order-' . $order->get_id(), 'sale' );
		mk_assert( $same === $sale->receipt_id, 'receipt_id — UUID v5 от организации, заказа и платежа' );

		// Выдан (без Kasa): мета заказа — массив со ссылками.
		\MasterKasa\Receipts\Repo::update( (int) $sale->id, array( 'status' => 'ISSUED', 'fiscal_number' => 'TEST-1', 'issued_at' => $now, 'register_env' => 'LOCAL', 'links' => wp_json_encode( array( 'dpsCheck' => 'https://cabinet.tax.gov.ua/x', 'public' => 'https://kasa.example/p' ) ) ) );
		\MasterKasa\Receipts\Links::on_issued( \MasterKasa\Receipts\Repo::get( (int) $sale->id ) );
		$meta = wc_get_order( $order->get_id() )->get_meta( Options::ORDER_META_RECEIPTS );
		mk_assert( is_array( $meta ) && 'TEST-1' === $meta[0]['fiscalNumber'] && 'https://kasa.example/p' === $meta[0]['publicUrl'], 'мета _masterkasa_receipts — массив с номером и публичной ссылкой' );
		$notes = wc_get_order_notes( array( 'order_id' => $order->get_id() ) );
		mk_assert( false !== strpos( $notes[0]->content, 'TEST-1' ), 'заметка в заказе о выдаче' );

		// Стадия 7: ссылка в письме WC только при включённой настройке (pre_wp_mail перехватывает отправку).
		\MasterKasa\Receipts\Repo::update( (int) $sale->id, array( 'register_env' => 'PRODUCTION' ) );
		\MasterKasa\Receipts\Links::refresh_order( $order->get_id() );
		$mails = array();
		add_filter(
			'pre_wp_mail',
			static function ( $null, $atts ) use ( &$mails ) {
				$mails[] = $atts;
				return true;
			},
			10,
			2
		);
		$send = static function () use ( $order ) {
			$emails = WC()->mailer()->get_emails();
			$emails['WC_Email_Customer_Completed_Order']->trigger( $order->get_id() );
		};
		$settings['link_in_emails'] = false;
		update_option( Options::SETTINGS, $settings );
		$send();
		mk_assert( $mails && false === strpos( (string) end( $mails )['message'], 'https://kasa.example/p' ), 'письмо WC без ссылки, пока настройка выключена' );
		$settings['link_in_emails'] = true;
		update_option( Options::SETTINGS, $settings );
		$send();
		mk_assert( false !== strpos( (string) end( $mails )['message'], 'https://kasa.example/p' ) && false !== strpos( (string) end( $mails )['message'], 'cabinet.tax.gov.ua' ), 'письмо WC «Виконано» со ссылкой на чек и ДПС' );
		$settings['link_in_emails'] = false;
		update_option( Options::SETTINGS, $settings );

		// Экспорт и удаление персональных данных (Інструменти → Експорт/Видалення персональних даних).
		$payload             = json_decode( $sale->payload, true );
		$payload['delivery'] = array(
			'email' => 'buyer@example.com',
			'name'  => 'Олена',
		);
		\MasterKasa\Receipts\Repo::update(
			(int) $sale->id,
			array(
				'payload'        => wp_json_encode( $payload ),
				'customer_label' => 'Олена Тест',
			)
		);
		$exporters = apply_filters( 'wp_privacy_personal_data_exporters', array() );
		$export    = call_user_func( $exporters['masterkasa']['callback'], 'buyer@example.com', 1 );
		mk_assert( $export['done'] && false !== strpos( wp_json_encode( $export['data'] ), 'TEST-1' ), 'экспортёр: чек заказа покупателя' );
		$erasers = apply_filters( 'wp_privacy_personal_data_erasers', array() );
		$erase   = call_user_func( $erasers['masterkasa']['callback'], 'buyer@example.com', 1 );
		$after   = \MasterKasa\Receipts\Repo::get( (int) $sale->id );
		mk_assert( $erase['items_removed'] && $erase['items_retained'] && null === $after->customer_label && false === strpos( (string) $after->payload, 'buyer@example.com' ), 'стиратель: имя и email убраны, фискальный чек сохранён' );

		// Возврат одной единицы — чек возврата; возврат только суммой части — NEEDS_REVIEW; удаление → SKIPPED.
		$items  = $order->get_items();
		$item   = reset( $items );
		$refund = wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => '100.00', 'line_items' => array( $item->get_id() => array( 'qty' => 1, 'refund_total' => '100.00' ) ) ) );
		mk_assert( as_has_scheduled_action( 'masterkasa_refund', array( $order->get_id(), $refund->get_id() ), Options::AS_GROUP ), 'хук возврата поставил задачу' );
		do_action( 'masterkasa_refund', $order->get_id(), $refund->get_id() );
		$ret = \MasterKasa\Receipts\Repo::find( $order->get_id(), 'RETURN', $refund->get_id() );
		mk_assert( $ret && 'PENDING' === $ret->status && false !== strpos( $ret->payload, '"quantity":"1.000"' ), 'возврат по строке: PENDING, 1 шт.' );
		$part = wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => '30.00' ) );
		do_action( 'masterkasa_refund', $order->get_id(), $part->get_id() );
		$nr = \MasterKasa\Receipts\Repo::find( $order->get_id(), 'RETURN', $part->get_id() );
		mk_assert( $nr && 'NEEDS_REVIEW' === $nr->status && 'RETURN_UNMATCHED' === $nr->skip_reason, 'возврат части суммой без строк — NEEDS_REVIEW' );
		$part_id = $part->get_id();
		$part->delete( true );
		$nr = \MasterKasa\Receipts\Repo::find( $order->get_id(), 'RETURN', $part_id );
		mk_assert( $nr && 'SKIPPED' === $nr->status && 'CANCELLED' === $nr->skip_reason, 'удаление возврата → SKIPPED CANCELLED' );

		// bacs: «Обробляється» — деньги получены.
		$b = wc_create_order();
		$b->add_product( $product, 1 );
		$b->set_payment_method( 'bacs' );
		$b->set_currency( 'UAH' );
		$b->calculate_totals();
		$b->save();
		$b->update_status( 'processing' );
		do_action( 'masterkasa_order', $b->get_id(), 'orders/paid' );
		$bs = \MasterKasa\Receipts\Repo::find( $b->get_id(), 'SALE' );
		mk_assert( $bs && 'PENDING' === $bs->status && false !== strpos( $bs->payload, 'account_transfer' ), 'bacs в «Обробляється»: PENDING, переказ з рахунку' );
		// Отмена неотправленного чека.
		$b->update_status( 'cancelled' );
		do_action( 'masterkasa_order', $b->get_id(), 'orders/cancelled' );
		$bc = \MasterKasa\Receipts\Repo::find( $b->get_id(), 'SALE' );
		mk_assert( 'SKIPPED' === $bc->status && 'CANCELLED' === $bc->skip_reason, 'отмена → SKIPPED CANCELLED' );

		// Стадия 9: заказ в евро. Настройка «fx_nbu» выключена — к НБУ ни одного запроса, CURRENCY.
		$nbu   = array();
		$watch = static function ( $pre, $args, $url ) use ( &$nbu ) {
			if ( false !== strpos( (string) $url, 'NBUStatService' ) ) {
				$nbu[] = (string) $url;
			}
			return $pre;
		};
		add_filter( 'pre_http_request', $watch, 0, 3 );
		$e = wc_create_order();
		$e->add_product( $product, 1 );
		$e->set_payment_method( 'bacs' );
		$e->set_currency( 'EUR' );
		$e->calculate_totals();
		$e->save();
		$e->update_status( 'processing' );
		do_action( 'masterkasa_order', $e->get_id(), 'orders/paid' );
		$es = \MasterKasa\Receipts\Repo::find( $e->get_id(), 'SALE' );
		mk_assert( 0 === count( $nbu ) && $es && 'SKIPPED' === $es->status && 'CURRENCY' === $es->skip_reason, 'пересчёт выключен: к НБУ запросов нет, CURRENCY (' . count( $nbu ) . ')' );
		// Включена — один запрос на валюту и дату, курс в nbu_rates, чек в гривнях с курсом в payload.
		$settings['fx_nbu'] = true;
		update_option( Options::SETTINGS, $settings );
		// Живой ответ НБУ 19.11.2026 (тот же, что tests/unit/fixtures/nbu-eur-20261119.json; tests/unit в контейнер не смонтирован).
		$fixture = "[\n{ \n\"r030\":978,\"txt\":\"Євро\",\"rate\":49.5717,\"cc\":\"EUR\",\"exchangedate\":\"19.11.2026\",\"special\":null\n }\n]\n";
		$fake    = static function ( $pre, $args, $url ) use ( $fixture ) {
			if ( false === strpos( (string) $url, 'NBUStatService' ) ) {
				return $pre;
			}
			mk_assert( 0 === $args['redirection'], 'запрос к НБУ без редиректов' );
			return array(
				'headers'  => array( 'content-type' => 'application/json' ),
				'body'     => $fixture,
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
				'filename' => null,
			);
		};
		add_filter( 'pre_http_request', $fake, 2, 3 );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $t( 'nbu_rates' ) ) );
		do_action( 'masterkasa_order', $e->get_id(), 'orders/paid' );
		$es = \MasterKasa\Receipts\Repo::find( $e->get_id(), 'SALE' );
		$ep = $es ? json_decode( (string) $es->payload, true ) : array();
		mk_assert( 1 === count( $nbu ) && $es && 'PENDING' === $es->status, 'пересчёт включён: один запрос, чек PENDING (' . count( $nbu ) . ', ' . ( $es ? $es->status . ' ' . $es->skip_reason : '—' ) . ')' );
		mk_assert( 495717 === (int) $es->total_kop && '4957.17' === $ep['payments'][0]['sum'] && 'EUR' === $ep['fx']['currency'] && 49571700 === $ep['fx']['rate_micro'], 'чек 100.00 EUR → 4957.17 грн, курс в payload' );
		mk_assert( '49571700' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT rate_micro FROM %i WHERE currency = %s', $t( 'nbu_rates' ), 'EUR' ) ), 'курс сохранён в nbu_rates' );
		mk_assert( 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE receipt_id = %s AND event = %s', $t( 'events' ), $es->receipt_id, 'order.converted' ) ), 'событие order.converted в истории чека' );
		remove_filter( 'pre_http_request', $fake, 2 );
		// НБУ недоступен (USD — курса в таблице нет): строки нет, задача заказа, выполненная самим
		// Action Scheduler, ставит себе повтор (раньше видела саму себя «запланированной» и не ставила).
		$down = static function ( $pre, $args, $url ) {
			return false !== strpos( (string) $url, 'NBUStatService' ) ? array(
				'headers'  => array(),
				'body'     => '<html>Service unavailable</html>',
				'response' => array(
					'code'    => 503,
					'message' => 'Service Unavailable',
				),
				'cookies'  => array(),
				'filename' => null,
			) : $pre;
		};
		add_filter( 'pre_http_request', $down, 2, 3 );
		$u = wc_create_order();
		$u->add_product( $product, 1 );
		$u->set_payment_method( 'bacs' );
		$u->set_currency( 'USD' );
		$u->calculate_totals();
		$u->save();
		as_unschedule_all_actions( 'masterkasa_order', array( $u->get_id(), 'orders/paid' ), Options::AS_GROUP );
		$job = as_enqueue_async_action( 'masterkasa_order', array( $u->get_id(), 'orders/paid' ), Options::AS_GROUP );
		ActionScheduler::runner()->process_action( $job, 'integration' );
		$retry = as_get_scheduled_actions(
			array(
				'hook'   => 'masterkasa_order',
				'args'   => array( $u->get_id(), 'orders/paid' ),
				'group'  => Options::AS_GROUP,
				'status' => ActionScheduler_Store::STATUS_PENDING,
			),
			'objects'
		);
		$next  = $retry ? reset( $retry )->get_schedule()->get_date() : null;
		mk_assert( null === \MasterKasa\Receipts\Repo::find( $u->get_id(), 'SALE' ) && $next && $next->getTimestamp() > time() + 200, 'НБУ недоступен: строки нет, задача заказа поставила повтор через ~5 мин' );
		remove_filter( 'pre_http_request', $down, 2 );
		remove_filter( 'pre_http_request', $watch, 0 );
		delete_transient( 'masterkasa_fx_try_' . $u->get_id() );
		$u->delete( true );
		$settings['fx_nbu'] = false;
		update_option( Options::SETTINGS, $settings );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $t( 'nbu_rates' ) ) );

		// Убрать за собой: заказы, товар, подключение; задачи AS этого шага.
		foreach ( array( $order, $b, $e ) as $o ) {
			wc_get_order( $o->get_id() )->delete( true );
		}
		$product->delete( true );
		as_unschedule_all_actions( '', array(), Options::AS_GROUP );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $t( 'receipts' ) ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $t( 'registers' ) ) );
		$wpdb->update( $t( 'connection' ), array( 'admin_api_key_cipher' => null, 'tenant_id' => null, 'site_url' => null, 'setup_status' => 'NONE' ), array( 'id' => 1 ) );
		$settings['mode'] = 'MANUAL';
		update_option( Options::SETTINGS, $settings );
		break;

	case 'hpos_off':
		mk_assert( ! \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled(), 'HPOS выключен' );
		break;

	default:
		WP_CLI::error( 'Неизвестный шаг: ' . $step );
}
WP_CLI::success( $step );
