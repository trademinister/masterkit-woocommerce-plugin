#!/usr/bin/env bash
# Интеграционные проверки на запущенном стенде wp-env (bin/stand.sh start).
# Сбрасывает плагин на стенде: удаляет и заново создаёт его таблицы.
set -euo pipefail
# wp-env перед каждой командой ходит на api.wordpress.org; без IPv6 Node иногда падает по ETIMEDOUT.
export NODE_OPTIONS="${NODE_OPTIONS:-} --dns-result-order=ipv4first --no-network-family-autoselection"
cd "$(dirname "$0")/.."

wpcli() { npx wp-env run cli "$@" 2>&1 | grep -v -E '^(ℹ|✔) |Container ' ; return "${PIPESTATUS[0]}"; }
check() { wpcli wp eval-file wp-content/masterkasa-tests/checks.php "$1"; }

# Чистый старт: прошлый прогон мог оставить данные.
wpcli bash -c ': > wp-content/debug.log'
wpcli wp plugin deactivate masterkasa || true
wpcli wp eval 'global $wpdb; foreach ( $wpdb->get_col( "SHOW TABLES LIKE \"{$wpdb->prefix}masterkasa\\_%\"" ) as $t ) { $wpdb->query( "DROP TABLE $t" ); } foreach ( array( "masterkasa_db_version", "masterkasa_settings", "masterkasa_offer" ) as $o ) { delete_option( $o ); }'
wpcli wp plugin activate masterkasa

check install
check install_failure
check idempotent
check reactivate
check hpos

check rest_routes
check payment_methods
check uktzed_csv
check product_fields
check pipeline
# Те же проверки на хранилище записей: синхронизировать заказы и выключить HPOS, затем вернуть.
wpcli wp wc hpos sync >/dev/null
wpcli wp wc hpos disable >/dev/null
check hpos_off
check pipeline
wpcli wp wc hpos sync >/dev/null
wpcli wp wc hpos enable >/dev/null
check hpos
check access_lost
check register_retry
check mail
check billing_with
# Без модуля: mu-plugin стенда выключает его фильтром masterkasa_load_module, пока стоит опция.
wpcli bash -c 'mkdir -p wp-content/mu-plugins && printf "%s\n" "<?php" "// Проверки MasterKasa: сборка без модуля Billing (bin/integration.sh)." "add_filter( \"masterkasa_load_module\", function ( \$load, \$module ) { return \"Billing\" === \$module && get_option( \"masterkasa_test_no_billing\" ) ? false : \$load; }, 10, 2 );" > wp-content/mu-plugins/masterkasa-test-modules.php'
wpcli wp option update masterkasa_test_no_billing 1 >/dev/null
check billing_without
wpcli wp option delete masterkasa_test_no_billing >/dev/null
# Вебхук настоящим HTTP-запросом: подпись, дедупликация, plain permalinks (?rest_route=).
token=$(check webhook_secret | sed -n 's/^TOKEN=//p')
url="http://localhost:8888/?rest_route=/masterkasa/v1/kasa/$token"
body='{"schemaVersion":1,"eventId":"ev-integration-1","eventType":"billing.offer_accepted","occurredAt":"2026-11-18T00:00:00Z"}'
ts=$(date +%s)
sig=$(printf '%s' "$ts.$body" | openssl dgst -sha256 -hmac whsec_integration -hex | sed 's/^.* //')
code() { curl -s -o /dev/null -w '%{http_code}' -X POST -H 'content-type: application/json' "$@" "$url"; }
[ "$(code -d "$body")" = 401 ] && echo "ok   вебхук без подписи — 401" || { echo "FAIL: вебхук без подписи"; exit 1; }
[ "$(code -H "x-masterkit-signature: t=$ts,v1=$sig" -d "$body ")" = 401 ] && echo "ok   изменённое тело — 401" || { echo "FAIL: изменённое тело"; exit 1; }
[ "$(code -H "x-masterkit-signature: t=$ts,v1=$sig" -d "$body")" = 200 ] && echo "ok   подписанный вебхук — 200" || { echo "FAIL: подписанный вебхук"; exit 1; }
[ "$(code -H "x-masterkit-signature: t=$ts,v1=$sig" -d "$body")" = 200 ] && echo "ok   повтор того же eventId — 200" || { echo "FAIL: повтор вебхука"; exit 1; }
check webhook_queued

check seed
wpcli wp plugin uninstall masterkasa --deactivate --skip-delete
check after_uninstall_default

wpcli wp plugin activate masterkasa
check set_delete_flag
wpcli wp plugin uninstall masterkasa --deactivate --skip-delete
check after_uninstall_full

wpcli wp plugin activate masterkasa
check install

# Экран WooCommerce → MasterKasa проверяется браузером (DoD п. 3), затем bin/check-log.sh.
log=$(wpcli bash -c 'cat wp-content/debug.log')
if grep -q "plugins/masterkasa" <<<"$log"; then
	echo "FAIL: в debug.log есть сообщения плагина:"; grep "plugins/masterkasa" <<<"$log"; exit 1
fi
echo "ok   debug.log без сообщений плагина"
echo "Integration: all checks passed"
