<?php

declare(strict_types=1);

namespace Pulsar\Config;

use NoDiscard;
use Pulsar\Api\Api;
use Pulsar\Config\Exception\ConfigException;

use function get_debug_type;
use function in_array;
use function is_bool;
use function is_int;
use function is_string;
use function mb_check_encoding;
use function preg_match;
use function sprintf;
use function strlen;
use function strtolower;
use function trim;

/**
 * Two-factor settings, checked by the constructor against what the services accept, so a
 * misconfiguration fails at boot naming its key. A cached copy is the signed result of that check.
 * @api
 */
#[Api(since: '1.0.0')]
final readonly class TwoFactorConfig implements ReportsUnknownKeys
{
    /** Keys read from the `auth.two_factor` sub-array of config/security.php. */
    private const array KNOWN_KEYS = [
        'enabled', 'issuer', 'code_digits', 'code_period', 'verification_window',
        'recovery_code_count', 'recovery_code_bytes', 'step_up_timeout_minutes',
        'recovery_code_algorithm_version', 'allow_in_memory',
    ];

    private const string PATH = 'security.auth.two_factor.';

    /** The recovery code format the configured size issues: 1 for 4 bytes, 2 for 8. */
    public int $recoveryCodeAlgorithmVersion;

    /**
     * @param int|null $recoveryCodeAlgorithmVersion Derived from `$recoveryCodeBytes`
     *     when null; a value naming the other format is refused.
     * @param list<string> $unknownKeys Keys present in the raw `two_factor` array that
     *     this DTO does not read — a misspelled `enabled` leaves second-factor
     *     enrolment off while the config file reads as if it were on.
     *
     * @throws ConfigException When a value is outside what the 2FA services accept.
     */
    public function __construct(
        public bool $enabled = false,
        public string $issuer = 'Pulsar',
        public int $codeDigits = 6,
        public int $codePeriod = 30,
        public int $verificationWindow = 1,
        public int $recoveryCodeCount = 8,
        public int $recoveryCodeBytes = 8,
        public int $stepUpTimeoutMinutes = 15,
        ?int $recoveryCodeAlgorithmVersion = null,
        public bool $allowInMemory = false,
        public array $unknownKeys = [],
    ) {
        // The TOTP bounds mirror TotpGenerator and TotpVerifier, which Config sits below;
        // TwoFactorConfigTest pins the two sets equal.
        if (!self::isLabelPart($issuer)) {
            throw ConfigException::invalidValue(
                self::PATH . 'issuer',
                'an issuer is visible UTF-8 of at most 128 bytes, without a colon or an invisible character',
            );
        }

        self::assertWithin('code_digits', $codeDigits, 6, 8, 'a TOTP code has 6 to 8 digits (RFC 4226)');
        self::assertWithin('code_period', $codePeriod, 15, 120, 'the TOTP period is 15 to 120 seconds');
        self::assertWithin('verification_window', $verificationWindow, 0, 2, 'the window accepts 0 to 2 adjacent time steps');
        self::assertWithin('recovery_code_count', $recoveryCodeCount, 1, 50, 'a recovery set holds 1 to 50 codes');

        // RecoveryCodeGenerator::algorithmVersionFor(), which Config sits below.
        $derived = match ($recoveryCodeBytes) {
            4 => 1,
            8 => 2,
            default => throw ConfigException::invalidValue(self::PATH . 'recovery_code_bytes', 'a recovery code is 4 or 8 bytes'),
        };

        self::assertWithin('step_up_timeout_minutes', $stepUpTimeoutMinutes, 1, 60, 'step-up authentication lasts 1 to 60 minutes');

        if ($recoveryCodeAlgorithmVersion !== null && $recoveryCodeAlgorithmVersion !== $derived) {
            throw ConfigException::invalidValue(
                self::PATH . 'recovery_code_algorithm_version',
                sprintf('%d-byte codes are format %d; the key can be left out, recovery_code_bytes decides', $recoveryCodeBytes, $derived),
            );
        }

        $this->recoveryCodeAlgorithmVersion = $derived;
    }

    /**
     * @return list<string>
     */
    public function unknownConfigKeys(): array
    {
        return $this->unknownKeys;
    }

    /**
     * A copy with two-factor authentication toggled. Used by compliance
     * enforcement to switch the subsystem on when the active regulatory profile
     * requires MFA in any scope.
     */
    #[NoDiscard]
    public function withEnabled(bool $enabled): self
    {
        return clone($this, ['enabled' => $enabled]);
    }

    /**
     * Build from a raw two-factor config array.
     *
     * An absent or null key takes its default. A present value that cannot be read
     * as its type is refused rather than defaulted: `(bool) 'false'` is true.
     *
     * @param array<string, mixed> $data
     *
     * @throws ConfigException When a value is unreadable or out of range, naming its key.
     */
    #[NoDiscard]
    public static function fromArray(array $data): self
    {
        /** @var mixed $version */
        $version = $data['recovery_code_algorithm_version'] ?? null;

        return new self(
            enabled: self::boolean($data, 'enabled', false),
            issuer: self::text($data, 'issuer', 'Pulsar'),
            codeDigits: self::integer($data, 'code_digits', 6),
            codePeriod: self::integer($data, 'code_period', 30),
            verificationWindow: self::integer($data, 'verification_window', 1),
            recoveryCodeCount: self::integer($data, 'recovery_code_count', 8),
            recoveryCodeBytes: self::integer($data, 'recovery_code_bytes', 8),
            stepUpTimeoutMinutes: self::integer($data, 'step_up_timeout_minutes', 15),
            recoveryCodeAlgorithmVersion: $version === null ? null : self::integer($data, 'recovery_code_algorithm_version', 0),
            allowInMemory: self::boolean($data, 'allow_in_memory', false),
            unknownKeys: UnknownKeys::collect($data, self::KNOWN_KEYS),
        );
    }

    /**
     * An int, or a string spelling a whole number as `env()` returns it.
     *
     * @param array<string, mixed> $data
     */
    private static function integer(array $data, string $key, int $default): int
    {
        /** @var mixed $value */
        $value = $data[$key] ?? null;

        if ($value === null) {
            return $default;
        }

        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^\s*-?\d+\s*$/', $value) === 1) {
            return (int) $value;
        }

        throw self::unreadable($key, 'a whole number', $value);
    }

    /**
     * A bool, 0 or 1, or the words `env()` hands over for one.
     *
     * @param array<string, mixed> $data
     */
    private static function boolean(array $data, string $key, bool $default): bool
    {
        /** @var mixed $value */
        $value = $data[$key] ?? null;

        if ($value === null) {
            return $default;
        }

        if (is_bool($value)) {
            return $value;
        }

        // Explicit whitespace list: PHP's default also strips NUL, so "on\0" would read as on.
        $word = is_int($value) || is_string($value) ? strtolower(trim((string) $value, " \t\n\r\v\f")) : null;

        if (in_array($word, ['true', '1', 'yes', 'on'], true)) {
            return true;
        }

        if (in_array($word, ['false', '0', 'no', 'off'], true)) {
            return false;
        }

        throw self::unreadable($key, 'true or false', $value);
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function text(array $data, string $key, string $default): string
    {
        /** @var mixed $value */
        $value = $data[$key] ?? null;

        if ($value === null) {
            return $default;
        }

        if (is_string($value)) {
            return $value;
        }

        throw self::unreadable($key, 'a string', $value);
    }

    private static function assertWithin(string $key, int $value, int $lowest, int $highest, string $rule): void
    {
        if ($value < $lowest || $value > $highest) {
            throw ConfigException::invalidValue(self::PATH . $key, $rule);
        }
    }

    /**
     * TotpGenerator::isLabelPart(), which Config sits below; TwoFactorConfigTest pins the
     * two to the same verdicts.
     */
    private static function isLabelPart(string $value): bool
    {
        return $value !== ''
            && strlen($value) <= 128
            && mb_check_encoding($value, 'UTF-8')
            && preg_match('/[\p{Cc}\p{Cf}\p{Cn}\p{Co}\p{Cs}:\x{02D0}\x{02F8}\x{0589}\x{05C3}\x{0703}\x{0704}\x{1361}\x{1365}\x{16EC}\x{1803}\x{1809}\x{205A}\x{2236}\x{2982}\x{A4FD}\x{A789}\x{FE13}\x{FE30}\x{FE55}\x{FF1A}]/u', $value) !== 1
            && preg_match('/^[\s\p{Z}\p{Mn}\p{Me}\x{115F}\x{1160}\x{2800}\x{3164}\x{FFA0}]*$/u', $value) !== 1;
    }

    private static function unreadable(string $key, string $expected, mixed $value): ConfigException
    {
        return ConfigException::invalidValue(
            self::PATH . $key,
            sprintf('expected %s, got %s', $expected, get_debug_type($value)),
        );
    }
}
