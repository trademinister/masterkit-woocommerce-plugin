<?php
/**
 * Схема плагина и правила dbDelta.
 *
 * @package MasterKasa
 */

use MasterKasa\Install\Schema;
use PHPUnit\Framework\TestCase;

/**
 * Проверки Schema без WordPress.
 */
final class SchemaTest extends TestCase {

	/** Зарезервированные слова MySQL, которые нельзя использовать как имена колонок без кавычек. */
	// manual — не зарезервировано по INFORMATION_SCHEMA.KEYWORDS, но MySQL 8.4.10 без кавычек его не разбирает
	// (CREATE TABLE payment_methods падал с ошибкой синтаксиса). Такие имена — только в обратных кавычках.
	const RESERVED = array( 'manual', 'key', 'keys', 'trigger', 'to', 'order', 'group', 'select', 'desc', 'index', 'range', 'read', 'write', 'release', 'condition', 'interval', 'match', 'usage', 'rank', 'row', 'rows', 'groups', 'option', 'references', 'function', 'system', 'lead', 'lag', 'window' );

	/**
	 * Колонки таблицы из её SQL.
	 *
	 * @param string $sql CREATE TABLE.
	 * @return string[]
	 */
	private static function column_names( $sql ) {
		$names = array();
		foreach ( explode( "\n", $sql ) as $line ) {
			if ( preg_match( '/^(`?)([a-z_]+)\1 (bigint|int|tinyint|varchar|char|text|longtext|datetime|date)\b/', $line, $m ) ) {
				$names[] = $m[2];
			}
		}
		return $names;
	}

	public function test_eleven_tables() {
		$this->assertCount( 11, Schema::tables() );
		$this->assertSame( Schema::tables(), array_keys( Schema::sql( 'wp_', '' ) ) );
	}

	public function test_sql_is_dbdelta_compatible() {
		foreach ( Schema::sql( 'wp_', 'DEFAULT CHARSET=utf8mb4' ) as $table => $sql ) {
			$this->assertStringStartsWith( 'CREATE TABLE wp_masterkasa_' . $table . " (\n", $sql, $table );
			$this->assertStringContainsString( "\nPRIMARY KEY  (id)", $sql, $table );
			$this->assertStringNotContainsString( 'FOREIGN KEY', $sql, $table );
			$this->assertStringNotContainsString( 'IF NOT EXISTS', $sql, $table );
			$this->assertDoesNotMatchRegularExpression( '/^\s*(UNIQUE )?INDEX /m', $sql, $table );
			$this->assertDoesNotMatchRegularExpression( '/,\s*\n?\)\s/', $sql, $table . ': trailing comma' );
		}
	}

	public function test_no_reserved_column_names() {
		foreach ( Schema::sql( 'wp_', '' ) as $table => $sql ) {
			$columns = self::column_names( $sql );
			$this->assertNotEmpty( $columns, $table );
			$bare = array();
			foreach ( explode( "\n", $sql ) as $line ) {
				if ( preg_match( '/^([a-z_]+) /', $line, $m ) ) {
					$bare[] = $m[1];
				}
			}
			$this->assertSame( array(), array_values( array_intersect( $bare, self::RESERVED ) ), $table . ': имя без обратных кавычек' );
			$this->assertSame( $columns, array_unique( $columns ), $table . ': duplicate column' );
		}
	}

	public function test_money_columns_are_bigint() {
		foreach ( Schema::sql( 'wp_', '' ) as $table => $sql ) {
			foreach ( explode( "\n", $sql ) as $line ) {
				if ( preg_match( '/^([a-z_]+_kop) (\S+)/', $line, $m ) ) {
					$this->assertSame( 'bigint(20)', $m[2], $table . '.' . $m[1] );
				}
				$this->assertDoesNotMatchRegularExpression( '/^[a-z_]+ (float|double|decimal)/', $line, $table );
			}
		}
	}
}
