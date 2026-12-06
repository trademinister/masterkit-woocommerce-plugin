#!/usr/bin/env bash
# Проверки релиза на отдельных стендах wp-env (каждый — свой конфиг, свой порт, свои контейнеры):
#   clean     — чистый WP + WC + Plugin Check: архив dist/masterkasa-<версия>.zip ставится как пользователь,
#               Plugin Check (статические и runtime-проверки), страницы плагина, деактивация, удаление
#               в обоих режимах (по умолчанию данные остаются; с delete_data_on_uninstall — стёрты);
#   previous  — предыдущие версии WordPress и WooCommerce (Requires at least / WC requires at least);
#   multisite — сеть: подсайт с отдельным подключением и таблицами, рядом Stripe и PDF Invoices.
# Пути плагина и dist в конфигах — от корня репозитория (wp-env разрешает их от текущего каталога).
# Каждый стенд останавливается в конце. Использование: bin/release-check.sh clean|previous|multisite
set -uo pipefail
# wp-env перед каждой командой ходит на api.wordpress.org; без IPv6 Node иногда падает по ETIMEDOUT.
export NODE_OPTIONS="${NODE_OPTIONS:-} --dns-result-order=ipv4first --no-network-family-autoselection"
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"
MODE=${1:?clean|previous|multisite}
CFG="tests/wp-env/$MODE.wp-env.json"
PORT=$(python3 -I -c 'import json,sys;print(json.load(open(sys.argv[1]))["port"])' "$CFG")
SITE="http://localhost:$PORT"
OUT="${RELEASE_CHECK_OUT:-${TMPDIR:-/tmp}/masterkasa-release}/$MODE"
mkdir -p "$OUT"
RC=0
FAILS=0
fail() { echo "FAIL $*"; RC=1; FAILS=$((FAILS + 1)); }
ok() { echo "ok   $*"; }
wpcli() { npx wp-env run cli --config="$CFG" "$@" 2>&1 | grep -v -E '^(ℹ|✔) |Container |^$' ; return "${PIPESTATUS[0]}"; }

npx wp-env start --config="$CFG" > "$OUT/start.log" 2>&1 || { tail -20 "$OUT/start.log"; exit 1; }
trap 'npx wp-env stop --config="$CFG" > /dev/null 2>&1' EXIT
wpcli bash -c 'mkdir -p wp-content/uploads wp-content/upgrade; chmod -R a+rwX wp-content/uploads wp-content/upgrade; touch wp-content/debug.log; chmod a+rw wp-content/debug.log; : > wp-content/debug.log' > /dev/null
echo "== $MODE: WordPress $(wpcli wp core version | tail -1), PHP $(wpcli php -r 'echo PHP_VERSION;' | tail -1)"

login() {
	J="$OUT/cookies.txt"
	rm -f "$J"
	curl -s -c "$J" -b "$J" -o /dev/null "$SITE/wp-login.php"
	curl -s -c "$J" -b "$J" -o /dev/null --data-urlencode log=admin --data-urlencode pwd=password --data-urlencode wp-submit=1 --data-urlencode testcookie=1 "$SITE/wp-login.php"
}
pages() { # $1 — путь подсайта ("" для главного), $2 — метка
	local before=$FAILS
	login
	for tab in overview connection settings receipts keys registers balance help; do
		code=$(curl -s -b "$J" -o "$OUT/$2-$tab.html" -w '%{http_code}' "$SITE$1/wp-admin/admin.php?page=masterkasa&tab=$tab")
		[ "$code" = 200 ] || fail "$2 $tab: HTTP $code"
		grep -q 'nav-tab-wrapper' "$OUT/$2-$tab.html" || fail "$2 $tab: нет вкладок плагина"
		grep -q -i 'fatal error\|warning</b>:\|notice</b>:\|deprecated</b>:' "$OUT/$2-$tab.html" && fail "$2 $tab: PHP-сообщение на странице"
	done
	code=$(curl -s -b "$J" -o "$OUT/$2-health.html" -w '%{http_code}' "$SITE$1/wp-admin/site-health.php")
	[ "$code" = 200 ] || fail "$2 Site Health: HTTP $code"
	[ "$FAILS" = "$before" ] && ok "$2: 8 вкладок и Site Health — HTTP 200 без сообщений PHP"
}
log_clean() {
	wpcli bash -c 'cat wp-content/debug.log' > "$OUT/debug.log"
	if grep -q -i 'masterkasa\|fatal' "$OUT/debug.log"; then fail "debug.log: $(grep -i -m3 'masterkasa\|fatal' "$OUT/debug.log")"; else ok "debug.log без сообщений плагина ($(grep -c . "$OUT/debug.log") строк всего)"; fi
}
tables() { wpcli wp db query "SHOW TABLES LIKE '${1}masterkasa\\_%'" --skip-column-names | grep -c masterkasa; }

case "$MODE" in
clean)
	VERSION=$(sed -n 's/^ \* Version: *//p' masterkasa/masterkasa.php)
	ZIP="dist/masterkasa-$VERSION.zip"
	[ -f "$ZIP" ] || { echo "нет $ZIP: сначала bin/build-zip.sh"; exit 1; }
	wpcli wp plugin delete masterkasa > /dev/null 2>&1
	wpcli wp plugin install "wp-content/dist/masterkasa-$VERSION.zip" > /dev/null || fail "архив не ставится"
	wpcli wp plugin activate woocommerce plugin-check masterkasa > /dev/null || fail "активация"
	[ "$(wpcli wp plugin get masterkasa --field=version | tail -1)" = "$VERSION" ] && ok "архив $ZIP установлен и активирован" || fail "версия после установки"
	[ "$(tables wp_)" -ge 10 ] && ok "таблицы плагина созданы ($(tables wp_))" || fail "таблиц $(tables wp_)"
	wpcli wp plugin check masterkasa --format=csv > "$OUT/plugin-check.csv"
	wpcli wp plugin check masterkasa --format=csv --require=./wp-content/plugins/plugin-check/cli.php > "$OUT/plugin-check-runtime.csv"
	for f in plugin-check plugin-check-runtime; do
		errors=$(grep -c ',ERROR,' "$OUT/$f.csv")
		warnings=$(grep -c ',WARNING,' "$OUT/$f.csv")
		echo "     $f: ошибок $errors, предупреждений $warnings ($OUT/$f.csv)"
		[ "$errors" = 0 ] || { fail "$f: ошибки"; grep ',ERROR,' "$OUT/$f.csv" | head -20; }
	done
	pages "" clean
	wpcli wp plugin deactivate masterkasa > /dev/null && ok "деактивация" || fail "деактивация"
	wpcli wp plugin uninstall masterkasa > /dev/null || fail "удаление"
	[ "$(tables wp_)" -ge 10 ] && wpcli wp option get masterkasa_db_version 2>/dev/null | grep -qE '^[0-9]+$' && ok "удаление по умолчанию: таблицы и версия схемы остались" || fail "удаление по умолчанию стёрло данные"
	wpcli wp plugin install "wp-content/dist/masterkasa-$VERSION.zip" --activate > /dev/null || fail "повторная установка"
	wpcli wp eval '$s = get_option( "masterkasa_settings" ); $s["delete_data_on_uninstall"] = true; update_option( "masterkasa_settings", $s );' > /dev/null
	wpcli wp plugin deactivate masterkasa > /dev/null
	wpcli wp plugin uninstall masterkasa > /dev/null || fail "удаление с delete_data_on_uninstall"
	[ "$(tables wp_)" = 0 ] && ! wpcli wp option get masterkasa_db_version 2>/dev/null | grep -qE '^[0-9]+$' && ! wpcli wp option get masterkasa_settings 2>/dev/null | grep -q delete_data && ok "удаление с delete_data_on_uninstall: таблиц, версии схемы и настроек нет" || fail "данные остались после полного удаления"
	log_clean
	;;
previous)
	echo "   WooCommerce $(wpcli wp plugin get woocommerce --field=version | tail -1)"
	wpcli wp plugin activate woocommerce masterkasa > /dev/null || fail "активация"
	[ "$(tables wp_)" -ge 10 ] && ok "активировано, таблиц $(tables wp_)" || fail "таблиц $(tables wp_)"
	pages "" previous
	wpcli wp plugin deactivate masterkasa > /dev/null && ok "деактивация" || fail "деактивация"
	log_clean
	;;
multisite)
	wpcli wp plugin activate woocommerce --network > /dev/null || fail "сетевая активация WooCommerce"
	wpcli wp plugin activate woocommerce-gateway-stripe woocommerce-pdf-invoices-packing-slips --network > /dev/null || fail "сетевая активация Stripe и PDF Invoices"
	wpcli wp site create --slug=shop2 --title="Shop 2" > /dev/null 2>&1
	SUB=$(wpcli wp site list --field=url | grep shop2 | tail -1)
	SUBID=$(wpcli wp site list --field=blog_id --url="$SUB" | tail -1)
	[ -n "$SUB" ] || fail "подсайт не создан"
	wpcli wp plugin activate masterkasa > /dev/null || fail "активация на главном сайте"
	wpcli wp plugin activate masterkasa --url="$SUB" > /dev/null || fail "активация на подсайте"
	[ "$(tables wp_)" -ge 10 ] && ok "главный сайт: таблиц $(tables wp_)" || fail "главный сайт: таблиц $(tables wp_)"
	[ "$(tables "wp_${SUBID}_")" -ge 10 ] && ok "подсайт $SUBID: свои таблицы ($(tables "wp_${SUBID}_"))" || fail "подсайт: таблиц $(tables "wp_${SUBID}_")"
	wpcli wp eval --url="$SUB" 'echo "CONN:", \MasterKasa\Connection::is_connected() ? "yes" : "no", "\n";' | grep -q 'CONN: *no' && ok "подсайт не подключён к Kasa: подключение у каждого сайта своё" || fail "подсайт видит подключение"
	for p in woocommerce-gateway-stripe woocommerce-pdf-invoices-packing-slips; do
		wpcli wp plugin is-active "$p" --network > /dev/null && ok "рядом активен $p" || fail "$p не активен"
	done
	pages "" main
	login
	curl -s -b "$J" -o /dev/null -L "$SITE/shop2/wp-admin/" # первый вход в админку подсайта WooCommerce уводит на свою настройку
	pages "/shop2" subsite
	log_clean
	;;
*) echo "неизвестный режим $MODE"; exit 1 ;;
esac
echo "RESULT $MODE=$RC"
exit $RC
