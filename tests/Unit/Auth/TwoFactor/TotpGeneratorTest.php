<?php

declare(strict_types=1);

namespace Pulsar\Tests\Unit\Auth\TwoFactor;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Pulsar\Auth\TwoFactor\TotpGenerator;

use function bin2hex;
use function hex2bin;
use function str_repeat;
use function strlen;
use function strtolower;
use function strtoupper;

#[CoversClass(TotpGenerator::class)]
final class TotpGeneratorTest extends TestCase
{
    private TotpGenerator $generator;

    protected function setUp(): void
    {
        $this->generator = new TotpGenerator();
    }

    #[Test]
    public function generateSecretReturnsRandomBytesOfCorrectLength(): void
    {
        $secret = $this->generator->generateSecret();

        self::assertSame(20, strlen($secret));

        $secret32 = $this->generator->generateSecret(32);

        self::assertSame(32, strlen($secret32));
    }

    #[Test]
    public function encodeSecretBase32ReturnsNonEmptyBase32String(): void
    {
        $secret = $this->generator->generateSecret();
        $encoded = $this->generator->encodeSecretBase32($secret);

        self::assertNotEmpty($encoded);
        self::assertMatchesRegularExpression('/^[A-Z2-7]+$/', $encoded);
    }

    #[Test]
    public function computeCodeReturnsSixDigitString(): void
    {
        $secret = $this->generator->generateSecret();
        $code = $this->generator->computeCode($secret, 1000000);

        self::assertSame(6, strlen($code));
        self::assertMatchesRegularExpression('/^\d{6}$/', $code);
    }

    #[Test]
    public function computeCodeIsDeterministicForSameSecretAndTimestamp(): void
    {
        $secret = $this->generator->generateSecret();
        $timestamp = 1000000;

        $code1 = $this->generator->computeCode($secret, $timestamp);
        $code2 = $this->generator->computeCode($secret, $timestamp);

        self::assertSame($code1, $code2);
    }

    #[Test]
    public function provisioningUriReturnsValidOtpauthFormat(): void
    {
        $secret = $this->generator->generateSecret();
        $uri = $this->generator->provisioningUri($secret, 'user@example.com', 'Pulsar');

        self::assertStringStartsWith('otpauth://totp/', $uri);
        self::assertStringContainsString('secret=', $uri);
        self::assertStringContainsString('issuer=Pulsar', $uri);
        self::assertStringContainsString('algorithm=SHA1', $uri);
        self::assertStringContainsString('digits=6', $uri);
        self::assertStringContainsString('period=30', $uri);
        self::assertStringContainsString('user%40example.com', $uri);
    }

    #[Test]
    public function computeCodeWithKnownTestVector(): void
    {
        // RFC 6238 test vector: 20-byte ASCII secret "12345678901234567890"
        $secret = '12345678901234567890';

        // At timestamp 59, time step = intdiv(59, 30) = 1
        $code1 = $this->generator->computeCode($secret, 59);
        self::assertMatchesRegularExpression('/^\d{6}$/', $code1);

        // The code must be deterministic: same secret + timestamp = same code
        $code2 = $this->generator->computeCode($secret, 59);
        self::assertSame($code1, $code2);

        // A different timestamp should generally produce a different code
        $codeDifferentTime = $this->generator->computeCode($secret, 90);
        // timestamp 90 => time step = intdiv(90, 30) = 3, which differs from step 1
        // This is overwhelmingly likely to be different
        self::assertMatchesRegularExpression('/^\d{6}$/', $codeDifferentTime);
    }

    /**
     * RFC 6238 Appendix B SHA-1 test vectors (8-digit mode).
     *
     * @return array<string, array{int, string}>
     */
    public static function rfc6238Sha1EightDigitProvider(): array
    {
        return [
            'T=59'          => [59,          '94287082'],
            'T=1111111109'  => [1111111109,  '07081804'],
            'T=1111111111'  => [1111111111,  '14050471'],
            'T=1234567890'  => [1234567890,  '89005924'],
            'T=2000000000'  => [2000000000,  '69279037'],
            'T=20000000000' => [20000000000, '65353130'],
        ];
    }

    #[Test]
    #[DataProvider('rfc6238Sha1EightDigitProvider')]
    public function rfc6238AppendixBEightDigitVectors(int $timestamp, string $expected): void
    {
        $generator8 = new TotpGenerator(codeDigits: 8);
        $secret = '12345678901234567890';

        $code = $generator8->computeCode($secret, $timestamp);

        self::assertSame($expected, $code, "RFC 6238 SHA-1 8-digit vector failed at T={$timestamp}");
    }

    /**
     * RFC 6238 Appendix B SHA-1 test vectors — 6-digit variants (last 6 digits of 8-digit values).
     *
     * @return array<string, array{int, string}>
     */
    public static function rfc6238Sha1SixDigitProvider(): array
    {
        return [
            'T=59'          => [59,          '287082'],
            'T=1111111109'  => [1111111109,  '081804'],
            'T=1111111111'  => [1111111111,  '050471'],
            'T=1234567890'  => [1234567890,  '005924'],
            'T=2000000000'  => [2000000000,  '279037'],
            'T=20000000000' => [20000000000, '353130'],
        ];
    }

    #[Test]
    #[DataProvider('rfc6238Sha1SixDigitProvider')]
    public function rfc6238AppendixBSixDigitVectors(int $timestamp, string $expected): void
    {
        $secret = '12345678901234567890';

        $code = $this->generator->computeCode($secret, $timestamp);

        self::assertSame($expected, $code, "RFC 6238 SHA-1 6-digit vector failed at T={$timestamp}");
    }

    #[Test]
    public function periodAndDigitsAccessors(): void
    {
        self::assertSame(30, $this->generator->period());
        self::assertSame(6, $this->generator->digits());

        $custom = new TotpGenerator(codeDigits: 8, period: 60);
        self::assertSame(60, $custom->period());
        self::assertSame(8, $custom->digits());
    }

    #[Test]
    public function decodeSecretBase32RoundtripsWithEncode(): void
    {
        $original = $this->generator->generateSecret();
        $encoded = $this->generator->encodeSecretBase32($original);
        $decoded = $this->generator->decodeSecretBase32($encoded);

        self::assertSame($original, $decoded);
    }

    #[Test]
    public function decodeSecretBase32ReturnsNullForInvalidCharacters(): void
    {
        self::assertNull($this->generator->decodeSecretBase32('!!!INVALID!!!'));
    }

    #[Test]
    public function decodeSecretBase32HandlesLowercaseInput(): void
    {
        $original = $this->generator->generateSecret();
        $encoded = $this->generator->encodeSecretBase32($original);
        $decoded = $this->generator->decodeSecretBase32(strtolower($encoded));

        self::assertSame($original, $decoded);
    }

    #[Test]
    public function decodeSecretBase32HandlesEmptyString(): void
    {
        $decoded = $this->generator->decodeSecretBase32('');

        self::assertSame('', $decoded);
    }

    #[Test]
    public function base32EncodeHandlesAllByteValues(): void
    {
        // Generate input where trailing bits < 5 exist (byte count not multiple of 5)
        $input = "\x00\xFF\x80\x3C\x01\xAB\xCD";
        $encoded = $this->generator->encodeSecretBase32($input);

        self::assertMatchesRegularExpression('/^[A-Z2-7]+$/', $encoded);

        $decoded = $this->generator->decodeSecretBase32($encoded);
        self::assertSame($input, $decoded);
    }

    #[Test]
    public function provisioningUriContainsAllParameters(): void
    {
        $secret = hex2bin('48656c6c6f21deadbeef') ?: '';
        $uri = $this->generator->provisioningUri($secret, 'dr.smith@hospital.org', 'SecureHealth');

        self::assertStringStartsWith('otpauth://totp/', $uri);
        self::assertStringContainsString('issuer=SecureHealth', $uri);
        self::assertStringContainsString('algorithm=SHA1', $uri);
        self::assertStringContainsString('digits=6', $uri);
        self::assertStringContainsString('period=30', $uri);
        self::assertStringContainsString('dr.smith%40hospital.org', $uri);
        self::assertStringContainsString('secret=', $uri);
    }

    #[Test]
    public function provisioningUriWithCustomAlgorithmAndPeriod(): void
    {
        $generator = new TotpGenerator(codeDigits: 8, period: 60, algorithm: 'sha256');
        $secret = $generator->generateSecret();
        $uri = $generator->provisioningUri($secret, 'admin@bank.com', 'TrustBank');

        self::assertStringContainsString('algorithm=SHA256', $uri);
        self::assertStringContainsString('digits=8', $uri);
        self::assertStringContainsString('period=60', $uri);
    }

    #[Test]
    public function computeCodeUsesCurrentTimeWhenTimestampNull(): void
    {
        $secret = $this->generator->generateSecret();

        $code = $this->generator->computeCode($secret);

        self::assertSame(6, strlen($code));
        self::assertMatchesRegularExpression('/^\d{6}$/', $code);
    }

    #[Test]
    public function computeCodeWithEightDigitGenerator(): void
    {
        $generator = new TotpGenerator(codeDigits: 8);
        $secret = $generator->generateSecret();

        $code = $generator->computeCode($secret, 1000000);

        self::assertSame(8, strlen($code));
        self::assertMatchesRegularExpression('/^\d{8}$/', $code);
    }

    #[Test]
    public function generateSecretProducesUniqueValues(): void
    {
        $secrets = [];
        for ($i = 0; $i < 10; $i++) {
            $secrets[] = bin2hex($this->generator->generateSecret());
        }

        $uniqueSecrets = array_unique($secrets);
        self::assertCount(10, $uniqueSecrets);
    }

    #[Test]
    public function base32EncodeSingleByte(): void
    {
        $encoded = $this->generator->encodeSecretBase32("\x00");
        self::assertMatchesRegularExpression('/^[A-Z2-7]+$/', $encoded);

        $decoded = $this->generator->decodeSecretBase32($encoded);
        self::assertSame("\x00", $decoded);
    }

    #[Test]
    public function base32EncodeExactFiveByteMultiple(): void
    {
        // 5 bytes = 8 base32 chars, no trailing bits
        $input = str_repeat("\xAB", 5);
        $encoded = $this->generator->encodeSecretBase32($input);

        self::assertSame(8, strlen($encoded));
        self::assertMatchesRegularExpression('/^[A-Z2-7]+$/', $encoded);

        $decoded = $this->generator->decodeSecretBase32($encoded);
        self::assertSame($input, $decoded);
    }

    #[Test]
    public function provisioningUriEncodesSpecialCharactersInAccountAndIssuer(): void
    {
        $secret = $this->generator->generateSecret();
        $uri = $this->generator->provisioningUri(
            $secret,
            'user name+special@firm.co',
            'My App & Co.',
        );

        self::assertStringContainsString('user%20name%2Bspecial%40firm.co', $uri);
        self::assertStringContainsString('My%20App%20%26%20Co.', $uri);
    }

    /**
     * @return iterable<string, array{int, int, string, string}>
     */
    public static function unsupportedParameters(): iterable
    {
        yield '5 digits' => [5, 30, 'sha1', '6 to 8 digits'];
        yield '9 digits' => [9, 30, 'sha1', '6 to 8 digits'];
        yield 'zero period' => [6, 0, 'sha1', '15 to 120 seconds'];
        yield '14-second period' => [6, 14, 'sha1', '15 to 120 seconds'];
        yield '121-second period' => [6, 121, 'sha1', '15 to 120 seconds'];
        yield 'md5' => [6, 30, 'md5', 'sha1, sha256 or sha512'];
    }

    /**
     * @return iterable<string, array{int, int, string}>
     */
    public static function supportedParameters(): iterable
    {
        yield 'lowest' => [6, 15, 'sha1'];
        yield 'highest' => [8, 120, 'sha512'];
        yield 'sha256' => [7, 30, 'sha256'];
        yield 'algorithm in upper case' => [6, 30, 'SHA256'];
    }

    #[Test]
    #[DataProvider('supportedParameters')]
    public function supportedParametersAreAccepted(int $digits, int $period, string $algorithm): void
    {
        $generator = new TotpGenerator(codeDigits: $digits, period: $period, algorithm: $algorithm);

        self::assertSame($digits, $generator->digits());
        self::assertSame($period, $generator->period());
        self::assertStringContainsString('algorithm=' . strtoupper($algorithm), $generator->provisioningUri('s', 'user', 'Bank'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unusableLabelParts(): iterable
    {
        yield 'colon in the issuer' => ['user', 'Bank:App'];
        yield 'colon in the account name' => ['a:b', 'Bank'];
        yield 'blank issuer' => ['user', ' '];
        yield 'zero-width issuer' => ['user', "\u{200B}"];
        yield 'control character' => ["user\n", 'Bank'];
        yield 'invalid UTF-8' => ['user', "\xff"];
        yield 'bidi override' => ['user', "\u{202E}Bank"];
        yield 'fullwidth colon' => ['user', "Bank\u{FF1A}App"];
        yield 'braille blank issuer' => ['user', "\u{2800}"];
        yield 'Hangul filler issuer' => ['user', "\u{3164}"];
        yield 'soft hyphen issuer' => ['user', "\u{00AD}"];
        yield 'variation selector issuer' => ['user', "\u{FE0F}"];
        yield 'lone combining mark issuer' => ['user', "\u{0301}"];
        yield 'unassigned code point' => ['user', "Bank\u{0378}"];
        yield 'private use code point' => ['user', "Bank\u{E000}"];
        yield 'Armenian full stop as a colon' => ['user', "Bank\u{0589}App"];
        yield 'empty account name' => ['', 'Bank'];
        yield 'one byte over the limit' => [str_repeat('a', TotpGenerator::MAX_LABEL_BYTES + 1), 'Bank'];
    }

    /**
     * Key Uri Format: neither label part may hold a colon, and an unreadable one shows
     * an authenticator entry nobody can recognise.
     */
    #[Test]
    #[DataProvider('unusableLabelParts')]
    public function aLabelPartTheUriCannotCarryIsRefused(string $accountName, string $issuer): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->generator->provisioningUri('secret', $accountName, $issuer);
    }

    #[Test]
    public function aLabelPartOfTheMaximumLengthIsCarried(): void
    {
        $longest = str_repeat('a', TotpGenerator::MAX_LABEL_BYTES);

        self::assertTrue(TotpGenerator::isLabelPart($longest));
        self::assertStringContainsString($longest, $this->generator->provisioningUri('secret', $longest, 'Bank'));
    }

    /**
     * The refusal names no value: a configured string reaches logs only by its own route.
     */
    #[Test]
    public function anUnsupportedAlgorithmIsNotEchoed(): void
    {
        try {
            new TotpGenerator(algorithm: "sha1\0<script>");
            self::fail('an unsupported algorithm was accepted');
        } catch (InvalidArgumentException $refused) {
            self::assertStringNotContainsString('script', $refused->getMessage());
        }
    }

    /**
     * Refused whatever zend.assertions says, so in production too, where an
     * assert() is never evaluated.
     */
    #[Test]
    #[DataProvider('unsupportedParameters')]
    public function unsupportedParametersAreRefused(int $digits, int $period, string $algorithm, string $reason): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains($reason);

        new TotpGenerator(codeDigits: $digits, period: $period, algorithm: $algorithm);
    }
}
