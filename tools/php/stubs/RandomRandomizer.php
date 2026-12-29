<?php

declare(strict_types=1);

namespace Random;

/**
 * Random\Randomizer with the RandomException every engine-backed method propagates
 * (php_random_bytes_throw, ext/random/engine_secure.c), which the bundled stubs omit.
 */
final class Randomizer
{
    public readonly Engine $engine;

    public function __construct(?Engine $engine = null) {}

    /**
     * @return int<0, max>
     *
     * @throws RandomException
     */
    public function nextInt(): int {}

    /**
     * @throws RandomException
     */
    public function nextFloat(): float {}

    /**
     * @throws RandomException
     */
    public function getFloat(float $min, float $max, IntervalBoundary $boundary = IntervalBoundary::ClosedOpen): float {}

    /**
     * @throws RandomException
     */
    public function getInt(int $min, int $max): int {}

    /**
     * @param positive-int $length
     *
     * @return non-empty-string
     *
     * @throws RandomException
     */
    public function getBytes(int $length): string {}

    /**
     * @param non-empty-string $string
     * @param positive-int $length
     *
     * @return non-empty-string
     *
     * @throws RandomException
     */
    public function getBytesFromString(string $string, int $length): string {}

    /**
     * @template TValue
     *
     * @param array<array-key, TValue> $array
     *
     * @return list<TValue>
     *
     * @throws RandomException
     */
    public function shuffleArray(array $array): array {}

    /**
     * @throws RandomException
     */
    public function shuffleBytes(string $bytes): string {}

    /**
     * @param non-empty-array<array-key, mixed> $array
     * @param positive-int $num
     *
     * @return non-empty-list<int|string>
     *
     * @throws RandomException
     */
    public function pickArrayKeys(array $array, int $num): array {}

    /**
     * @return array<array-key, mixed>
     */
    public function __serialize(): array {}

    /**
     * @param array<array-key, mixed> $data
     */
    public function __unserialize(array $data): void {}
}
