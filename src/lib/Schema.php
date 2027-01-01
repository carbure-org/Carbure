<?php

/**
 * Schema.php
 *
 * What the database already has: the code runs before a migration is applied, and checks
 * the table or the column that it adds. Each answer is read once per request, and all of
 * them are forgotten once migrations are applied (Migrator::migrate()).
 *
 * @author     Ludovic Toinel
 * @copyright  2026 Carbure App
 */

namespace Carbure\Lib;

final class Schema {

    /**
     * Answers already read: "table", "table.column" "table.column null" or "table.column 'value'" => there or not
     * @var array<string, bool>
     */
    private static array $known = [];

    /**
     * Whether a table exists.
     *
     * @param string $table The table
     * @return bool
     */
    public static function hasTable(string $table): bool
    {
        return self::$known[$table] ??= Db::queryOne("SELECT 1 FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?", "s", $table) !== null;
    }

    /**
     * Whether a column exists.
     *
     * @param string $table  The table
     * @param string $column The column
     * @return bool
     */
    public static function hasColumn(string $table, string $column): bool
    {
        return self::$known["$table.$column"] ??= Db::queryOne("SELECT 1 FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?", "ss", $table, $column) !== null;
    }

    /**
     * Whether a column exists and accepts NULL.
     *
     * @param string $table  The table
     * @param string $column The column
     * @return bool
     */
    public static function isNullable(string $table, string $column): bool
    {
        return self::$known["$table.$column null"] ??= Db::queryOne("SELECT 1 FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? AND IS_NULLABLE = 'YES'", "ss", $table, $column) !== null;
    }

    /**
     * Whether an enum column accepts a value.
     *
     * @param string $table  The table
     * @param string $column The column
     * @param string $value  The value
     * @return bool
     */
    public static function hasEnumValue(string $table, string $column, string $value): bool
    {
        return self::$known["$table.$column '$value'"] ??= Db::queryOne("SELECT 1 FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? AND LOCATE(?, COLUMN_TYPE) > 0", "sss",
            $table, $column, "'$value'") !== null;
    }

    /**
     * Forget the answers: the schema has changed.
     *
     * @return void
     */
    public static function forget(): void
    {
        self::$known = [];
    }
}
