<?php

declare(strict_types=1);

namespace Pulsar\Auth\TwoFactor;

use InvalidArgumentException;
use Pulsar\Api\Api;
use Random\Engine\Secure;
use Random\RandomException;
use Random\Randomizer;

use function chr;
use function hash_hmac;
use function in_array;
use function intdiv;
use function mb_check_encoding;
use function ord;
use function pack;
use function preg_match;
use function rawurlencode;
use function sprintf;
use function str_pad;
use function strlen;
use function strpos;
use function strtolower;
use function strtoupper;
use function substr;
use function unpack;

/**
 * TOTP (Time-Based One-Time Password) generator per RFC 6238.
 * @api
 */
#[Api(since: '1.0.0')]
final readonly class TotpGenerator
{
    /** The HMAC functions RFC 6238 names for TOTP. */
    public const array ALGORITHMS = ['sha1', 'sha256', 'sha512'];

    /** RFC 4226 §5.3 and the Key Uri Format define 6 to 8 digits; authenticator apps support no more. */
    public const int MIN_DIGITS = 6;

    public const int MAX_DIGITS = 8;

    /** Seconds per step; RFC 6238 §5.2 recommends 30, and a longer step lengthens every code's life. */
    public const int MIN_PERIOD = 15;

    public const int MAX_PERIOD = 120;

    /** Bytes per label part; a QR code carrying the URI holds a few hundred bytes in all. */
    public const int MAX_LABEL_BYTES = 128;

    private Randomizer $randomizer;

    /** @var int<6, 8> */
    private int $codeDigits;

    /** @var int<15, 120> */
    private int $period;

    /** @var 'sha1'|'sha256'|'sha512' */
    private string $algorithm;

    /**
     * @throws InvalidArgumentException When a parameter is outside what RFC 6238 and this generator support
     */
    public function __construct(
        int $codeDigits = 6,
        int $period = 30,
        string $algorithm = 'sha1',
        ?Randomizer $randomizer = null,
    ) {
        // Checked whatever zend.assertions says.
        if ($codeDigits < self::MIN_DIGITS || $codeDigits > self::MAX_DIGITS) {
            throw new InvalidArgumentException(sprintf('A TOTP code has 6 to 8 digits; %d was given.', $codeDigits));
        }

        if ($period < self::MIN_PERIOD || $period > self::MAX_PERIOD) {
            throw new InvalidArgumentException(sprintf('A TOTP period is 15 to 120 seconds; %d was given.', $period));
        }

        $normalised = strtolower($algorithm);

        if (!in_array($normalised, self::ALGORITHMS, true)) {
            throw new InvalidArgumentException('A TOTP algorithm is sha1, sha256 or sha512.');
        }

        $this->codeDigits = $codeDigits;
        $this->period = $period;
        $this->algorithm = $normalised;
        $this->randomizer = $randomizer ?? new Randomizer(new Secure());
    }

    /**
     * Get the TOTP period in seconds.
     *
     * @return int<15, 120>
     */
    public function period(): int
    {
        return $this->period;
    }

    /**
     * Get the number of digits in generated codes.
     *
     * @return int<6, 8>
     */
    public function digits(): int
    {
        return $this->codeDigits;
    }

    /**
     * Generate a cryptographically random secret.
     *
     * @param positive-int $length Length in bytes (default 20 for SHA-1 compatibility)
     *
     * @throws RandomException
     */
    public function generateSecret(int $length = 20): string
    {
        return $this->randomizer->getBytes($length);
    }

    /**
     * Encode a binary secret as Base32 for QR code provisioning.
     */
    public function encodeSecretBase32(string $secret): string
    {
        return self::base32Encode($secret);
    }

    /**
     * Compute a TOTP code for the given secret and time.
     *
     * @param string $secret Raw binary secret
     * @param int|null $timestamp Unix timestamp (defaults to current time)
     */
    public function computeCode(string $secret, ?int $timestamp = null): string
    {
        $timestamp ??= time();
        $counter = intdiv($timestamp, $this->period);

        return $this->generateHotp($secret, $counter);
    }

    /**
     * Generate a provisioning URI for QR code scanning.
     *
     * @throws InvalidArgumentException When the issuer or account name cannot be a Key Uri label part
     */
    public function provisioningUri(string $secret, string $accountName, string $issuer): string
    {
        self::requireLabelPart('issuer', $issuer);
        self::requireLabelPart('account name', $accountName);

        $base32Secret = $this->encodeSecretBase32($secret);

        return sprintf(
            'otpauth://totp/%s:%s?secret=%s&issuer=%s&algorithm=%s&digits=%d&period=%d',
            rawurlencode($issuer),
            rawurlencode($accountName),
            $base32Secret,
            rawurlencode($issuer),
            strtoupper($this->algorithm),
            $this->codeDigits,
            $this->period,
        );
    }

    /**
     * Whether a string can be a Key Uri label part (issuer or account name): assigned,
     * visible UTF-8 of at most MAX_LABEL_BYTES, with no colon, colon lookalike, control,
     * format or unassigned character, and not made of combining marks alone.
     */
    public static function isLabelPart(string $value): bool
    {
        return $value !== ''
            && strlen($value) <= self::MAX_LABEL_BYTES
            && mb_check_encoding($value, 'UTF-8')
            && preg_match('/[\p{Cc}\p{Cf}\p{Cn}\p{Co}\p{Cs}:\x{02D0}\x{02F8}\x{0589}\x{05C3}\x{0703}\x{0704}\x{1361}\x{1365}\x{16EC}\x{1803}\x{1809}\x{205A}\x{2236}\x{2982}\x{A4FD}\x{A789}\x{FE13}\x{FE30}\x{FE55}\x{FF1A}]/u', $value) !== 1
            && preg_match('/^[\s\p{Z}\p{Mn}\p{Me}\x{115F}\x{1160}\x{2800}\x{3164}\x{FFA0}]*$/u', $value) !== 1;
    }

    private static function requireLabelPart(string $name, string $value): void
    {
        if (!self::isLabelPart($value)) {
            throw new InvalidArgumentException(sprintf(
                'A TOTP %s is visible UTF-8 of at most %d bytes, without a colon or an invisible character.',
                $name,
                self::MAX_LABEL_BYTES,
            ));
        }
    }

    /**
     * HOTP generation per RFC 4226.
     */
    private function generateHotp(string $secret, int $counter): string
    {
        // Pack counter as 8-byte big-endian
        $counterBytes = pack('J', $counter);

        $hash = hash_hmac($this->algorithm, $counterBytes, $secret, true);

        // Dynamic truncation
        $offset = ord($hash[strlen($hash) - 1]) & 0x0F;
        /** @var array<int, int> $unpacked */
        $unpacked = unpack('N', substr($hash, $offset, 4));
        $code = ($unpacked[1] & 0x7FFFFFFF) % (10 ** $this->codeDigits);

        return str_pad((string) $code, $this->codeDigits, '0', STR_PAD_LEFT);
    }

    /**
     * Decode a Base32-encoded string back to binary.
     *
     * @return string|null The decoded binary string, or null if the input contains invalid characters
     */
    public function decodeSecretBase32(string $input): ?string
    {
        return self::base32Decode($input);
    }

    /**
     * RFC 4648 Base32 encoding (no padding).
     */
    private static function base32Encode(string $data): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $result = '';
        $buffer = 0;
        $bitsLeft = 0;

        for ($i = 0; $i < strlen($data); $i++) {
            $buffer = ($buffer << 8) | ord($data[$i]);
            $bitsLeft += 8;

            while ($bitsLeft >= 5) {
                $bitsLeft -= 5;
                $result .= $alphabet[($buffer >> $bitsLeft) & 0x1F];
            }
        }

        if ($bitsLeft > 0) {
            $result .= $alphabet[($buffer << (5 - $bitsLeft)) & 0x1F];
        }

        return $result;
    }

    /**
     * RFC 4648 Base32 decoding.
     */
    private static function base32Decode(string $input): ?string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $input = strtoupper($input);
        $result = '';
        $buffer = 0;
        $bitsLeft = 0;

        for ($i = 0; $i < strlen($input); $i++) {
            $val = strpos($alphabet, $input[$i]);

            if ($val === false) {
                return null;
            }

            $buffer = ($buffer << 5) | $val;
            $bitsLeft += 5;

            if ($bitsLeft >= 8) {
                $bitsLeft -= 8;
                $result .= chr(($buffer >> $bitsLeft) & 0xFF);
            }
        }

        return $result;
    }
}
