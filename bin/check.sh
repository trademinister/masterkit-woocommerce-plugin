#!/usr/bin/env bash
# Все локальные проверки одной командой. Выход ≠ 0 при любой ошибке.
set -euo pipefail
cd "$(dirname "$0")/.."

echo "== php -l"
find masterkasa tests -name '*.php' -print0 | xargs -0 -n1 php -l >/dev/null
echo "ok"
echo "== phpcs (WooCommerce-Core, PHPCompatibilityWP 7.4+)"
vendor/bin/phpcs -q
echo "ok"
echo "== phpstan"
vendor/bin/phpstan analyse --memory-limit=1G --no-progress
echo "== phpunit"
vendor/bin/phpunit
echo "All local checks passed"
