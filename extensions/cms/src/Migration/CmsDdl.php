<?php

declare(strict_types=1);

namespace Pulsar\Extension\Cms\Migration;

use Pulsar\Api\Api;
use Pulsar\Database\Driver;

/**
 * Lightweight DDL adapter for CMS migrations.
 *
 * Handles common PostgreSQL type and default substitutions for SQLite and MySQL.
 * Structural differences (indexes, CHECK constraints) are handled per-migration
 * with driver conditionals.
 *
 * @psalm-api Static utility class invoked by name from CMS migration files.
 *            The migrations themselves are anonymous-class file returns loaded
 *            by the migration runner.
 * @api
 */
#[Api(since: '1.0.0')]
final class CmsDdl
{
    /**
     * Adapt PostgreSQL DDL to the target driver.
     *
     * Handles: TIMESTAMPTZ, JSONB, TSVECTOR, DOUBLE PRECISION, DEFAULT NOW(), the
     * defaults of TEXT and JSONB columns, and generated columns.
     * Does NOT handle structural differences (indexes, CHECK constraints); those
     * are handled per-migration with driver conditionals.
     */
    public static function adapt(string $sql, Driver $driver): string
    {
        // Universal: NOW() → CURRENT_TIMESTAMP (ISO SQL, all drivers)
        $sql = str_replace('DEFAULT NOW()', 'DEFAULT CURRENT_TIMESTAMP', $sql);

        return match ($driver) {
            Driver::PostgreSQL => $sql,
            Driver::SQLite => strtr($sql, [
                'TIMESTAMPTZ' => 'TEXT',
                'JSONB' => 'TEXT',
                'TSVECTOR' => 'TEXT',
                'DOUBLE PRECISION' => 'REAL',
            ]),
            Driver::MySQL => self::inTheOrderOfMySql(strtr($sql, [
                'TIMESTAMPTZ' => 'DATETIME',
                'JSONB' => 'JSON',
                'TSVECTOR' => 'TEXT',
                'DOUBLE PRECISION' => 'DOUBLE',
            ])),
        };
    }

    /**
     * MySQL gives a default value to a TEXT or a JSON column only when it is written as an expression, and reads
     * NOT NULL only after what generates a column.
     */
    private static function inTheOrderOfMySql(string $sql): string
    {
        return (string) preg_replace(
            ["/\\b(TEXT|JSON)( NOT NULL)? DEFAULT ('[^']*')/", '/NOT NULL (GENERATED ALWAYS AS \(.*?\) STORED)/s'],
            ['$1$2 DEFAULT ($3)', '$1 NOT NULL'],
            $sql,
        );
    }
}
