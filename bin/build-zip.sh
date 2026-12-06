#!/usr/bin/env bash
# Сборка masterkasa-<version>.zip для каталога WordPress.org. Каждое правило релиза — проверка,
# которая роняет сборку (правила каталога WordPress.org).
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"
P=masterkasa
fail() { echo "BUILD FAILED: $*" >&2; exit 1; }
# --without-billing: архив без модуля src/Billing/ (баланс Kasa) — для площадки, которая не примет его
# (на WordPress.org подаётся полный архив). Из архива уходят каталог модуля, его переводы и абзацы readme между
# «<!-- billing:start -->» и «<!-- billing:end -->»; сборка падает, если строка модуля осталась.
WITHOUT_BILLING=0
for arg in "$@"; do
	case "$arg" in
		--without-billing) WITHOUT_BILLING=1 ;;
		*) fail "неизвестный параметр $arg" ;;
	esac
done

# 1. Версия одна во всех местах.
v_header=$(sed -n 's/^ \* Version: *//p' $P/masterkasa.php)
v_const=$(sed -n "s/^define( 'MASTERKASA_VERSION', '\(.*\)' );/\1/p" $P/masterkasa.php)
v_readme=$(sed -n 's/^Stable tag: *//p' $P/readme.txt)
v_changelog=$(grep -m1 -oE 'version [0-9]+\.[0-9]+\.[0-9]+' $P/changelog.txt | cut -d' ' -f2)
[ -n "$v_header" ] || fail "нет Version в заголовке"
for v in "$v_const" "$v_readme" "$v_changelog"; do
	[ "$v" = "$v_header" ] || fail "версии расходятся: header=$v_header const=$v_const readme=$v_readme changelog=$v_changelog"
done
grep -q 'https://kasa.masterkit.ua/privacy/' $P/readme.txt || fail "в readme нет ссылки на политику конфиденциальности"
grep -q "^= $v_header " $P/readme.txt || fail "в readme.txt нет записи changelog для $v_header"

# 1a. readme и заголовок по правилам WordPress.org .
name_header=$(sed -n 's/^ \* Plugin Name: *//p' $P/masterkasa.php)
name_readme=$(sed -n '1s/^=== \(.*\) ===$/\1/p' $P/readme.txt)
[ "$name_header" = "$name_readme" ] || fail "Plugin Name «$name_header» и заголовок readme «$name_readme» расходятся"
[ "$(sed -n 's/^ \* Text Domain: *//p' $P/masterkasa.php)" = "$P" ] || fail "Text Domain не равен слагу $P"
slug=$(echo "$name_header" | tr 'A-Z' 'a-z' | sed 's/[^a-z0-9]\+/-/g; s/^-//; s/-$//')
[ "$slug" = "$P" ] || fail "слаг из Plugin Name будет «$slug», а папка и text domain — $P"
size=$(wc -c < $P/readme.txt)
[ "$size" -le 10240 ] || fail "readme.txt $size байт: больше 10 КБ (оставьте в readme только свежий changelog)"
tags=$(sed -n 's/^Tags: *//p' $P/readme.txt | tr ',' '\n' | grep -c .)
[ "$tags" -ge 1 ] && [ "$tags" -le 5 ] || fail "тегов $tags, нужно 1–5"
short=$(awk 'NR>1 && /^$/ {blank=1; next} blank && NF {print; exit}' $P/readme.txt)
[ -n "$short" ] && [ "$(printf %s "$short" | wc -m)" -le 150 ] || fail "короткое описание пусто или длиннее 150 символов"
for h in 'External services' 'Installation' 'Frequently Asked Questions' 'Screenshots' 'Changelog'; do grep -q "^== $h ==" $P/readme.txt || fail "в readme нет раздела $h"; done
if grep -rni shopify $P; then fail "слово Shopify в плагине"; fi
# Код публичный: комментарии на английском, без ссылок на закрытые репозитории и внутренние документы.
if grep -rnE 'masterkit-kasa|projects_trademinister|docs/(port|integration|schema|woocommerce)|[a-z]+\.tsx?:[0-9]|PROMPT-STAGE|/root/' $P; then fail "внутренняя ссылка в плагине"; fi
if grep -rnP '^\s*(\*|//|/\*).*\p{Cyrillic}|\s//\s.*\p{Cyrillic}' $P --include='*.php' --include='*.js' --include='*.css'; then fail "комментарий не на английском"; fi

# 2. Tested up to / WC tested up to — по живым релизам, до minor.
wp_live=$(curl -fsS https://api.wordpress.org/core/version-check/1.7/ | python3 -c 'import json,sys;print(json.load(sys.stdin)["offers"][0]["version"])') || fail "не получить версию WordPress"
wc_live=$(curl -fsS https://api.wordpress.org/plugins/info/1.0/woocommerce.json | python3 -c 'import json,sys;print(json.load(sys.stdin)["version"])') || fail "не получить версию WooCommerce"
mm() { echo "$1" | cut -d. -f1,2; }
wc_tested=$(sed -n 's/^ \* WC tested up to: *//p' $P/masterkasa.php)
readme_tested=$(sed -n 's/^Tested up to: *//p' $P/readme.txt)
grep -q "^ \* Tested up to:" $P/masterkasa.php && fail "Tested up to — только в readme.txt (Plugin Check: plugin_header_tested_up_to_not_allowed)"
[ "$readme_tested" = "$(mm "$wp_live")" ] || fail "readme Tested up to $readme_tested, а WordPress сейчас $wp_live"
[ "$wc_tested" = "$(mm "$wc_live")" ] || fail "WC tested up to $wc_tested, а WooCommerce сейчас $wc_live"

# 3. Подавления правил безопасности только inline.
if grep -E 'WordPress\.(Security|DB)' phpcs.xml.dist | grep -q 'severity'; then fail "severity-подавление WordPress.Security/DB в phpcs.xml.dist"; fi

# 4. Запрещённые строки (свои тарифы, заглушки).
if grep -rniE 'trial|upgrade to|pro version|coming soon|скоро будет' $P --include='*.php' --include='*.js' --include='*.txt' --include='*.po'; then
	fail "запрещённые строки в плагине"
fi

# 5. Переводы.
[ -f $P/languages/masterkasa-uk.mo ] || fail "нет uk .mo (bin/i18n.sh)"
[ $P/languages/masterkasa-uk.po -nt $P/languages/masterkasa-uk.mo ] && fail "uk.po новее .mo: запустите bin/i18n.sh"
find $P -name '*.php' -print0 | xargs -0 -n1 php -l >/dev/null || fail "php -l"

# 6. Архив: только рантайм.
mkdir -p dist
zip="dist/$P-$v_header.zip"
[ "$WITHOUT_BILLING" = "1" ] && zip="dist/$P-$v_header-without-billing.zip"
if [ -e "$zip" ] && [ "${FORCE:-0}" != "1" ]; then fail "$zip уже есть: отправленную версию не пересобирать, поднимите версию (FORCE=1 — только если не отправлялась)"; fi
rm -f "$zip"
tmp=$(mktemp -d)
cp -a "$ROOT/$P" "$tmp/$P"
find "$tmp/$P" -name '.DS_Store' -delete
if [ "$WITHOUT_BILLING" = "1" ]; then
	rm -rf "$tmp/$P/src/Billing"
	python3 -I bin/strip-module-po.py src/Billing/ "$tmp/$P/languages/masterkasa.pot" "$tmp/$P/languages/masterkasa-uk.po" > "$tmp/module-strings.txt"
	msgfmt -o "$tmp/$P/languages/masterkasa-uk.mo" "$tmp/$P/languages/masterkasa-uk.po" || fail "msgfmt без модуля"
	for f in readme.txt changelog.txt; do
		python3 -I -c 'import re,sys; p=sys.argv[1]; s=open(p,encoding="utf-8").read(); open(p,"w",encoding="utf-8").write(re.sub(r"<!-- billing:start -->.*?<!-- billing:end -->\n?", "", s, flags=re.S))' "$tmp/$P/$f"
	done
	[ -s "$tmp/module-strings.txt" ] || fail "не найдено ни одной строки модуля в переводах: проверка бессмысленна"
	python3 -I - "$tmp/$P" "$tmp/module-strings.txt" <<'PY' || fail "в архиве без модуля остались строки модуля"
# Строка модуля ищется целиком: в PHP — литералом, в .pot/.po — msgid, в .mo — записью каталога.
# Подстрока не годится: «Kasa balance» входит в строки ядра об ожидании пополнения.
# В тексте (readme, changelog) — служебные метки модуля; его абзацы вырезаны по маркерам.
import json, os, re, sys
root, listfile = sys.argv[1], sys.argv[2]
strings = [json.loads(l) for l in open(listfile, encoding='utf-8') if l.strip()]
marks = ['masterkasa_billing', 'src/Billing', 'MasterKasa\\Billing', 'tab=balance', 'billing:start', 'billing:end', 'Balance tab']
bad = []
for d, _, files in os.walk(root):
    for f in files:
        path = os.path.join(d, f)
        rel = os.path.relpath(path, root)
        raw = open(path, 'rb').read()
        text = raw.decode('utf-8', 'ignore')
        hits = [m for m in marks if m in text]
        if f.endswith('.php'):
            calls = re.findall(r"\b(?:__|_e|_x|_ex|_n|_nx|esc_html__|esc_html_e|esc_html_x|esc_attr__|esc_attr_e|esc_attr_x)\(\s*'((?:[^'\\]|\\.)*)'", text)
            calls = {c.replace("\\'", "'") for c in calls}
            hits += [s for s in strings if s in calls]
            hits += ["'balance'"] if "'balance'" in text else []
        elif f.endswith(('.po', '.pot')):
            hits += [s for s in strings if '\nmsgid ' + json.dumps(s, ensure_ascii=False) + '\n' in text]
        elif f.endswith('.mo'):
            hits += [s for s in strings if b'\0' + s.encode('utf-8') + b'\0' in raw]
        bad += [(rel, h[:60]) for h in hits]
for b in bad:
    print('  ', *b)
sys.exit(1 if bad else 0)
PY
	echo "Без модуля: убрано строк перевода $(wc -l < "$tmp/module-strings.txt"), строк модуля в архиве нет"
else
	sed -i '/<!-- billing:\(start\|end\) -->/d' "$tmp/$P/readme.txt" "$tmp/$P/changelog.txt"
fi
(cd "$tmp" && zip -qr "$ROOT/$zip" "$P")
rm -rf "$tmp"
if unzip -Z1 "$zip" | grep -E '(^|/)(vendor|node_modules|tests|assets-src|bin|docs)/|composer\.|package\.json|phpcs|phpstan|phpunit'; then fail "в архиве лишнее"; fi
[ "$(unzip -Z1 "$zip" | cut -d/ -f1 | sort -u)" = "$P" ] || fail "в архиве не одна папка $P"
echo "Built $zip (WP $wp_live, WC $wc_live)"
unzip -Z1 "$zip"
