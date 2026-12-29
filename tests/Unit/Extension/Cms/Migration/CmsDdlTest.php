<?php

declare(strict_types=1);

namespace Pulsar\Tests\Unit\Extension\Cms\Migration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Pulsar\Database\Driver;
use Pulsar\Extension\Cms\Migration\CmsDdl;

/**
 * What the definitions of the CMS, written for PostgreSQL, become for the two other engines.
 */
#[CoversClass(CmsDdl::class)]
final class CmsDdlTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string, string}> The definition, then what each engine reads
     */
    public static function definitions(): iterable
    {
        yield 'a time' => [
            'at TIMESTAMPTZ NOT NULL DEFAULT NOW()',
            'at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP',
            'at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
            'at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP',
        ];
        yield 'a text and a document with a default value' => [
            "body TEXT NOT NULL DEFAULT '', data JSONB DEFAULT '{}', note TEXT DEFAULT NULL",
            "body TEXT NOT NULL DEFAULT '', data JSONB DEFAULT '{}', note TEXT DEFAULT NULL",
            "body TEXT NOT NULL DEFAULT (''), data JSON DEFAULT ('{}'), note TEXT DEFAULT NULL",
            "body TEXT NOT NULL DEFAULT '', data TEXT DEFAULT '{}', note TEXT DEFAULT NULL",
        ];
        yield 'two generated columns' => [
            "a INT NOT NULL GENERATED ALWAYS AS (COALESCE(b, 0)) STORED,\nc INT NOT NULL GENERATED ALWAYS AS (\nd\n) STORED",
            "a INT NOT NULL GENERATED ALWAYS AS (COALESCE(b, 0)) STORED,\nc INT NOT NULL GENERATED ALWAYS AS (\nd\n) STORED",
            "a INT GENERATED ALWAYS AS (COALESCE(b, 0)) STORED NOT NULL,\nc INT GENERATED ALWAYS AS (\nd\n) STORED NOT NULL",
            "a INT NOT NULL GENERATED ALWAYS AS (COALESCE(b, 0)) STORED,\nc INT NOT NULL GENERATED ALWAYS AS (\nd\n) STORED",
        ];
        yield 'a number and a search index' => [
            'score DOUBLE PRECISION, words TSVECTOR',
            'score DOUBLE PRECISION, words TSVECTOR',
            'score DOUBLE, words TEXT',
            'score REAL, words TEXT',
        ];
    }

    #[Test]
    #[DataProvider('definitions')]
    public function aDefinitionIsWrittenForEachEngine(string $definition, string $postgreSql, string $mySql, string $sqlite): void
    {
        self::assertSame($postgreSql, CmsDdl::adapt($definition, Driver::PostgreSQL));
        self::assertSame($mySql, CmsDdl::adapt($definition, Driver::MySQL));
        self::assertSame($sqlite, CmsDdl::adapt($definition, Driver::SQLite));
    }
}
