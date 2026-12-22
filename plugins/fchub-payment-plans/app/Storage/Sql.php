<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Storage;

final class Sql
{
    /**
     * @param array<string, mixed> $row
     */
    public static function insert(\wpdb $wpdb, string $table, array $row): int
    {
        $columns = [];
        $placeholders = [];
        $values = [];

        foreach ($row as $column => $value) {
            $columns[] = '`' . self::column($column) . '`';

            if ($value === null) {
                $placeholders[] = 'NULL';
                continue;
            }

            $placeholders[] = self::placeholder($value);
            $values[] = $value;
        }

        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            self::table($table),
            implode(', ', $columns),
            implode(', ', $placeholders),
        );

        self::query($wpdb, $sql, $values);

        return $wpdb->insert_id;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $where
     */
    public static function update(\wpdb $wpdb, string $table, array $row, array $where): bool
    {
        $sets = [];
        $whereSql = [];
        $values = [];

        foreach ($row as $column => $value) {
            $columnSql = '`' . self::column($column) . '`';
            if ($value === null) {
                $sets[] = $columnSql . ' = NULL';
                continue;
            }

            $sets[] = $columnSql . ' = ' . self::placeholder($value);
            $values[] = $value;
        }

        foreach ($where as $column => $value) {
            $columnSql = '`' . self::column($column) . '`';
            if ($value === null) {
                $whereSql[] = $columnSql . ' IS NULL';
                continue;
            }

            $whereSql[] = $columnSql . ' = ' . self::placeholder($value);
            $values[] = $value;
        }

        $sql = sprintf(
            'UPDATE %s SET %s WHERE %s',
            self::table($table),
            implode(', ', $sets),
            implode(' AND ', $whereSql),
        );

        self::query($wpdb, $sql, $values);

        return true;
    }

    public static function arrayMode(): mixed
    {
        return defined('ARRAY_A') ? ARRAY_A : 'ARRAY_A';
    }

    /**
     * @param list<mixed> $values
     */
    private static function query(\wpdb $wpdb, string $sql, array $values): void
    {
        $prepared = $values === [] ? $sql : $wpdb->prepare($sql, ...$values);
        $result = $wpdb->query($prepared);

        if ($result === false) {
            $message = $wpdb->last_error !== ''
                ? $wpdb->last_error
                : 'Database write failed.';

            throw new \RuntimeException($message);
        }
    }

    private static function placeholder(mixed $value): string
    {
        return is_int($value) ? '%d' : '%s';
    }

    private static function table(string $table): string
    {
        if (! preg_match('/^[A-Za-z0-9_]+$/', $table)) {
            throw new \InvalidArgumentException('Invalid database table name.');
        }

        return $table;
    }

    private static function column(string $column): string
    {
        if (! preg_match('/^[A-Za-z0-9_]+$/', $column)) {
            throw new \InvalidArgumentException('Invalid database column name.');
        }

        return $column;
    }
}
