#!/usr/bin/env bash
# debug.log стенда без сообщений плагина (notice, deprecation, fatal).
set -euo pipefail
# wp-env перед каждой командой ходит на api.wordpress.org; без IPv6 Node иногда падает по ETIMEDOUT.
export NODE_OPTIONS="${NODE_OPTIONS:-} --dns-result-order=ipv4first --no-network-family-autoselection"
cd "$(dirname "$0")/.."
log=$(npx wp-env run cli bash -c 'cat wp-content/debug.log' 2>&1 | grep -v -E '^(ℹ|✔) |Container ')
if grep -q "plugins/masterkasa" <<<"$log"; then
	echo "FAIL: в debug.log есть сообщения плагина:"; grep "plugins/masterkasa" <<<"$log"; exit 1
fi
echo "ok   debug.log без сообщений плагина ($(grep -c . <<<"$log" || true) строк всего)"
