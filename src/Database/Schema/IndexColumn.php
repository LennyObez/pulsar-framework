<?php

declare(strict_types=1);

namespace Pulsar\Database\Schema;

use Pulsar\Api\Api;

/**
 * One column of an index, with the ordering it is stored in.
 *
 * Most index columns need nothing but a name, and {@see IndexOperations::ensure()} takes
 * plain strings for those. This exists for the ones where the order the rows are stored in
 * is the point: a listing that reads "newest first" scans a descending index forwards and
 * an ascending one backwards, and only the first can stop early.
 *
 * `$nullsLast` is separate from the direction because the engines disagree about the
 * default. PostgreSQL sorts NULLs first under `DESC` and last under `ASC`; MySQL and SQLite
 * do the opposite. A column that is nullable and ordered therefore has three
 * distinguishable states, not two, and leaving it null here means "whatever this engine
 * does" rather than any particular answer.
 *
 * Not every engine can express the ordering. MySQL has honoured `DESC` in an index since
 * 8.0, and only PostgreSQL takes a `NULLS` clause there; ask
 * {@see \Pulsar\Database\Dialect\DialectInterface::supportsNullsOrdering()} before relying
 * on that half. Getting it wrong costs a scan direction, never a wrong row.
 *
 * Two more things decide which rows a unique index takes for the same: what stands in for a
 * NULL ({@see nullAs()}), and how a text longer than a key is compared ({@see long()}).
 * @api
 */
#[Api(since: '1.0.0')]
final readonly class IndexColumn
{
    public function __construct(
        public string $name,
        public bool $descending = false,
        public ?bool $nullsLast = null,
        public ?string $nullAs = null,
        public bool $isLong = false,
    ) {}

    /**
     * With a value in place of NULL: no engine takes two NULLs for the same, so a unique index would let the rows
     * without a value repeat. MariaDB cannot index an expression, and lets them.
     */
    public static function nullAs(string $name, string $value): self
    {
        return new self($name, nullAs: $value);
    }

    /**
     * A text that may exceed the 3,072 bytes of a MySQL key. There, a unique index compares its digest, and another
     * one keeps its first 255 characters; the other engines keep it whole.
     */
    public static function long(string $name): self
    {
        return new self($name, isLong: true);
    }

    /**
     * Descending, which is the reason this class is usually reached for.
     */
    public static function desc(string $name, ?bool $nullsLast = null): self
    {
        return new self($name, descending: true, nullsLast: $nullsLast);
    }
}
