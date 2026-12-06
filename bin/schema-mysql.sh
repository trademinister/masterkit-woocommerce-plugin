#!/usr/bin/env bash
# Схема плагина на разных серверах баз данных: wp-env — только MariaDB, а MySQL 8.4.10 не разбирал колонку
# manual без кавычек (payment_methods не создавалась). Каждый CREATE TABLE из Schema::sql() выполняется
# во временном контейнере; ждём 11 таблиц. Контейнеры mk-schema-* удаляются в конце.
# Использование: bin/schema-mysql.sh [образ ...]   (по умолчанию mysql:8.4.10 mysql:8.4 mysql:8.0 mariadb:11)
# SCHEMA_PHP=<файл> — проверить другой Schema.php (например, старую версию).
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
SCHEMA_PHP="${SCHEMA_PHP:-$ROOT/masterkasa/src/Install/Schema.php}"
IMAGES=("$@")
[ ${#IMAGES[@]} -gt 0 ] || IMAGES=(mysql:8.4.10 mysql:8.4 mysql:8.0 mariadb:11)
SQL="$(mktemp)"
trap 'rm -f "$SQL"; docker ps -aq --filter name=mk-schema- | xargs -r docker rm -f > /dev/null 2>&1' EXIT
php -r 'define("ABSPATH", "/"); require $argv[1]; foreach ( \MasterKasa\Install\Schema::sql( "wp_", "DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci" ) as $s ) { echo $s, "\n"; }' "$SCHEMA_PHP" > "$SQL" || exit 1
EXPECTED=$(grep -c '^CREATE TABLE' "$SQL")
RC=0
for img in "${IMAGES[@]}"; do
	name="mk-schema-$(echo "$img" | tr -c 'a-z0-9' '-')"
	docker rm -f "$name" > /dev/null 2>&1
	docker run -d --rm --name "$name" -e MYSQL_ROOT_PASSWORD=x -e MARIADB_ROOT_PASSWORD=x -e MYSQL_DATABASE=mk -e MARIADB_DATABASE=mk "$img" > /dev/null || { echo "FAIL $img: контейнер не запустился"; RC=1; continue; }
	client=mysql
	docker exec "$name" sh -c 'command -v mysql' > /dev/null 2>&1 || client=mariadb
	for _ in $(seq 1 90); do docker exec "$name" "$client" -uroot -px mk -e 'SELECT 1' > /dev/null 2>&1 && break; sleep 2; done
	version=$(docker exec "$name" "$client" -uroot -px -N -e 'SELECT VERSION()' 2>/dev/null)
	err=$(docker exec -i "$name" "$client" -uroot -px mk < "$SQL" 2>&1 | grep -v -i 'using a password')
	count=$(docker exec "$name" "$client" -uroot -px -N mk -e "SHOW TABLES LIKE 'wp\\_masterkasa\\_%'" 2>/dev/null | grep -c masterkasa)
	if [ "$count" = "$EXPECTED" ] && [ -z "$err" ]; then
		echo "ok   $img ($version): таблиц $count из $EXPECTED"
	else
		echo "FAIL $img ($version): таблиц $count из $EXPECTED ${err:+— $err}"
		RC=1
	fi
	docker rm -f "$name" > /dev/null 2>&1
done
echo "RESULT schema-mysql=$RC"
exit $RC
