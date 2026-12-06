#!/usr/bin/env bash
# Переводы: make-pot по PHP плагина, обновление uk.po из словаря, сборка .mo. Нужен запущенный стенд.
# Падает, если в uk.po осталась непереведённая строка.
set -euo pipefail
# wp-env перед каждой командой ходит на api.wordpress.org; без IPv6 Node иногда падает по ETIMEDOUT.
export NODE_OPTIONS="${NODE_OPTIONS:-} --dns-result-order=ipv4first --no-network-family-autoselection"
cd "$(dirname "$0")/.."
P=wp-content/plugins/masterkasa
wpcli() { npx wp-env run cli "$@" 2>&1 | grep -v -E '^(ℹ|✔) |Container ' ; return "${PIPESTATUS[0]}"; }

wpcli wp i18n make-pot "$P" "$P/languages/masterkasa.pot" --slug=masterkasa --domain=masterkasa \
	--exclude=languages --headers='{"Report-Msgid-Bugs-To":"https://kasa.masterkit.ua"}' --skip-audit
python3 -I bin/i18n-merge.py masterkasa/languages/masterkasa.pot masterkasa/languages/masterkasa-uk.po bin/i18n-uk.json
rm -f masterkasa/languages/*.json masterkasa/languages/*.mo
wpcli wp i18n make-mo "$P/languages"
ls masterkasa/languages
