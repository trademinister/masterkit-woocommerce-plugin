#!/usr/bin/env bash
# Сквозная проверка на стенде против мока Kasa (tests/mock-kasa/router.php), сценарий —
# tests/e2e/mock-flow.js: подключение с офертой → переподключение → смена адреса → ротация ключа →
# ключ кассы с подтверждением → оферта → потеря доступа → чеки заказов (стадия 5) → отключение.
# Нужен запущенный стенд (npx wp-env start). Мок слушает только адрес docker-моста и
# останавливается в конце; константа MASTERKASA_API_URL на стенде убирается.
# E2E_LOCALE=uk — тот же сценарий с интерфейсом на украинском.
set -euo pipefail
# wp-env перед каждой командой ходит на api.wordpress.org; без IPv6 Node иногда падает по ETIMEDOUT.
export NODE_OPTIONS="${NODE_OPTIONS:-} --dns-result-order=ipv4first --no-network-family-autoselection"
cd "$(dirname "$0")/.."
MOCK_IP=$(ip -4 addr show docker0 | grep -oP 'inet \K[0-9.]+')
PORT=3990
STATE=$(mktemp)
LOCALE=${E2E_LOCALE:-en}
wpcli() { npx wp-env run cli "$@" 2>&1 | grep -v -E '^(ℹ|✔) |Container ' ; return "${PIPESTATUS[0]}"; }

PREV_CURRENCY=$(wpcli wp option get woocommerce_currency | tail -1)
PREV_COUNTRY=$(wpcli wp option get woocommerce_default_country | tail -1)
MOCK_KASA_STATE="$STATE" php -S "$MOCK_IP:$PORT" tests/mock-kasa/router.php >/dev/null 2>&1 &
MOCK_PID=$!
cleanup() {
	kill "$MOCK_PID" 2>/dev/null || true
	wpcli wp config delete MASTERKASA_API_URL >/dev/null || true
	wpcli wp config delete MASTERKASA_NBU_URL >/dev/null || true
	wpcli wp config set WP_HOME http://localhost:8888 >/dev/null || true
	wpcli wp user meta delete admin locale >/dev/null || true
	wpcli wp option update woocommerce_currency "$PREV_CURRENCY" >/dev/null || true
	wpcli wp option update woocommerce_default_country "$PREV_COUNTRY" >/dev/null || true
	rm -f "$STATE"
}
trap cleanup EXIT

# Чистое состояние плагина: подключение, кассы, тестовые чеки, оферта, задачи и переходы прошлых прогонов.
wpcli wp config set MASTERKASA_API_URL "http://host.docker.internal:$PORT" >/dev/null
wpcli wp config set MASTERKASA_NBU_URL "http://host.docker.internal:$PORT/NBUStatService/v1/statdirectory/exchange" >/dev/null
wpcli wp config set WP_HOME http://localhost:8888 >/dev/null
if [ "$LOCALE" = uk ]; then wpcli wp user meta update admin locale uk >/dev/null; else wpcli wp user meta delete admin locale >/dev/null || true; fi
wpcli wp eval 'global $wpdb; $wpdb->query( "UPDATE {$wpdb->prefix}masterkasa_connection SET admin_api_key_cipher=NULL, admin_key_expires_at=NULL, admin_principal_id=NULL, totp_secret_cipher=NULL, mfa_token_cipher=NULL, kasa_webhook_id=NULL, kasa_webhook_secret_cipher=NULL, tenant_id=NULL, site_url=NULL, setup_status=\"NONE\", setup_error=NULL, setup_attempts=0, setup_next_at=NULL, owner_confirmed=0, owner_email=NULL, owner_tax_id=NULL, owner_name=NULL, company_name=NULL, company_short_name=NULL, tax_office_code=NULL, tax_office_name=NULL, cabinet_objects=NULL, cabinet_prro=NULL, cabinet_error_code=NULL, cabinet_error=NULL, cabinet_synced_at=NULL, reader_key_id=NULL, reader_principal_id=NULL, reader_key_issued_at=NULL, reader_key_expires_at=NULL" ); foreach ( array( "registers", "credentials", "trade_points", "dps_forms", "mail" ) as $mk_t ) { $wpdb->query( "DELETE FROM {$wpdb->prefix}masterkasa_{$mk_t}" ); } $wpdb->query( "DELETE FROM {$wpdb->prefix}masterkasa_receipts" ); foreach ( wc_get_orders( array( "limit" => -1, "type" => "shop_order", "status" => "any" ) ) as $o ) { $o->delete( true ); } $wpdb->query( "DELETE FROM {$wpdb->prefix}masterkasa_events" ); $wpdb->query( "DELETE FROM {$wpdb->prefix}masterkasa_payment_methods" ); $s0 = get_option( "masterkasa_settings" ); $s0["tax_letter_map"] = array(); $s0["mode"] = "MANUAL"; $s0["auto_trigger"] = "PAID"; $s0["send_receipt_email"] = false; foreach ( array( "first_fiscal_celebrated", "setup_dismissed", "setup_mode_ack", "link_in_emails", "link_in_account", "fx_nbu" ) as $k7 ) { unset( $s0[ $k7 ] ); } update_option( "masterkasa_settings", $s0 ); $wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE \"%masterkasa_connect%\" OR option_name LIKE \"masterkasa_lock_%\" OR option_name LIKE \"%masterkasa_katottg_%\"" ); delete_option( "masterkasa_offer" ); delete_option( "masterkasa_billing_cache" ); delete_transient( "masterkasa_billing_last_invoice" ); $wpdb->query( "DELETE FROM {$wpdb->prefix}masterkasa_nbu_rates" ); $wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE \"%masterkasa_fx_try_%\"" ); $wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE \"%masterkasa_inv_qr_%\"" ); $s = get_option( "masterkasa_settings" ); $s["active_register_id"] = null; update_option( "masterkasa_settings", $s ); as_unschedule_all_actions( "", array(), "masterkasa" );' >/dev/null
# Свежий стенд с DISABLE_WP_CRON: миграция хранилища Action Scheduler не запускалась, и
# `wp action-scheduler run --group` не видит группы. Довести миграцию (локальные данные стенда).
wpcli wp action-scheduler migrate >/dev/null || true # повтор отвечает «уже выполнено» с кодом 1
# Картинка-заглушка WooCommerce пропадает из uploads стенда: пересоздать её штатным кодом WC (иначе 404 в консоли).
wpcli wp eval 'if ( ! file_exists( get_attached_file( (int) get_option( "woocommerce_placeholder_image" ) ) ) ) { delete_option( "woocommerce_placeholder_image" ); $m = new ReflectionMethod( "WC_Install", "create_placeholder_image" ); $m->setAccessible( true ); $m->invoke( null ); }' >/dev/null
# После перезапуска wp-env структура ссылок «красивая», а .htaccess в контейнере нет: /wp-json/ — 404,
# асинхронные проверки Site Health не приходят. Записать правила заново.
wpcli wp rewrite flush --hard >/dev/null
# Стадия 5: магазин в гривнях (Україна), включены «Оплата при отриманні» и «Банківський переказ»,
# у администратора заполнен адрес — блочный checkout оформляется без ввода полей.
wpcli wp eval '$st = array_keys( WC()->countries->get_states( "UA" ) ); update_option( "woocommerce_currency", "UAH" ); update_option( "woocommerce_default_country", "UA:" . $st[0] ); foreach ( array( "cod", "bacs" ) as $g ) { $o = get_option( "woocommerce_{$g}_settings", array() ); $o["enabled"] = "yes"; update_option( "woocommerce_{$g}_settings", $o ); } $c = new WC_Customer( 1 ); $c->set_billing_first_name( "Олена" ); $c->set_billing_last_name( "Тест" ); $c->set_billing_email( "buyer@example.com" ); $c->set_billing_phone( "+380671234567" ); $c->set_billing_country( "UA" ); $c->set_billing_state( $st[0] ); $c->set_billing_city( "Київ" ); $c->set_billing_postcode( "01001" ); $c->set_billing_address_1( "вул. Хрещатик, 1" ); $c->save();' >/dev/null
wpcli bash -c ': > wp-content/debug.log'

mkdir -p tests/e2e/screens
E2E_LOCALE="$LOCALE" MOCK_IP="$MOCK_IP" MOCK_PORT="$PORT" node tests/e2e/mock-flow.js tests/e2e/screens/mock
curl -s "http://$MOCK_IP:$PORT/mock/log" > "tests/e2e/screens/mock-$LOCALE-kasa.log"
bin/check-log.sh
echo "E2E (mock Kasa, $LOCALE): passed"
