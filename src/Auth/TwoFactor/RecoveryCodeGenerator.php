<?php

declare(strict_types=1);

namespace Pulsar\Auth\TwoFactor;

use InvalidArgumentException;
use Pulsar\Api\Api;
use Random\Engine\Secure;
use Random\RandomException;
use Random\Randomizer;

use function bin2hex;
use function ord;
use function sprintf;
use function str_replace;
use function strlen;
use function strtoupper;
use function substr;

/**
 * Generates recovery codes in XXXX-XXXX-XXXX-XXXX format (64-bit entropy).
 *
 * Each code is 16 hex characters (8 bytes of randomness) with optional
 * checksum group for typo detection.
 * @api
 */
#[Api(since: '1.0.0')]
final readonly class RecoveryCodeGenerator
{
    private Randomizer $randomizer;

    /** A set holds at least one code; more than fifty is a list nobody keeps safely. */
    public const int MIN_COUNT = 1;

    public const int MAX_COUNT = 50;

    /** @var 4|8 */
    private int $bytesPerCode;

    /**
     * @param int $bytesPerCode 8 for XXXX-XXXX-XXXX-XXXX, or 4 for the legacy XXXX-XXXX
     *
     * @throws InvalidArgumentException When the size has no code format
     */
    public function __construct(
        ?Randomizer $randomizer = null,
        int $bytesPerCode = 8,
    ) {
        if ($bytesPerCode !== 4 && $bytesPerCode !== 8) {
            throw new InvalidArgumentException(sprintf(
                'A recovery code is 4 or 8 bytes; %d bytes has no code format.',
                $bytesPerCode,
            ));
        }

        $this->randomizer = $randomizer ?? new Randomizer(new Secure());
        $this->bytesPerCode = $bytesPerCode;
    }

    /**
     * The recovery-set algorithm version the generated codes belong to: 1 for 32-bit, 2 for 64-bit.
     *
     * @return 1|2
     */
    public static function algorithmVersionFor(int $bytesPerCode): int
    {
        return $bytesPerCode === 4 ? 1 : 2;
    }

    /**
     * @return 1|2
     */
    public function algorithmVersion(): int
    {
        return self::algorithmVersionFor($this->bytesPerCode);
    }

    /**
     * Generate a set of recovery codes.
     *
     * @param int $count Number of codes to generate, MIN_COUNT to MAX_COUNT
     * @return list<string> Recovery codes in XXXX-XXXX-XXXX-XXXX format
     *
     * @throws InvalidArgumentException When the count is outside what a set may hold
     * @throws RandomException
     */
    public function generate(int $count = 8): array
    {
        if ($count < self::MIN_COUNT || $count > self::MAX_COUNT) {
            throw new InvalidArgumentException(sprintf(
                'A recovery set holds %d to %d codes; %d was requested.',
                self::MIN_COUNT,
                self::MAX_COUNT,
                $count,
            ));
        }

        $codes = [];

        for ($i = 0; $i < $count; $i++) {
            $bytes = $this->randomizer->getBytes($this->bytesPerCode);
            $hex = strtoupper(bin2hex($bytes));

            $codes[] = match ($this->bytesPerCode) {
                4 => sprintf('%s-%s', substr($hex, 0, 4), substr($hex, 4, 4)),
                default => sprintf(
                    '%s-%s-%s-%s',
                    substr($hex, 0, 4),
                    substr($hex, 4, 4),
                    substr($hex, 8, 4),
                    substr($hex, 12, 4),
                ),
            };
        }

        return $codes;
    }

    /**
     * Compute a 2-hex-char checksum for a recovery code.
     *
     * XORs all bytes of the canonical (no dashes) hex representation to produce
     * a single byte used for typo detection.
     */
    public static function checksum(string $code): string
    {
        $canonical = self::canonicalize($code);
        $bytes = hex2bin($canonical);

        if ($bytes === false) {
            return '00';
        }

        $xor = 0;
        for ($i = 0; $i < strlen($bytes); $i++) {
            $xor ^= ord($bytes[$i]);
        }

        return strtoupper(sprintf('%02X', $xor));
    }

    /**
     * Canonicalize a recovery code: uppercase, strip dashes and spaces.
     */
    public static function canonicalize(string $code): string
    {
        return strtoupper(str_replace(['-', ' '], '', $code));
    }
}
