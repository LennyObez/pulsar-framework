<?php

declare(strict_types=1);

namespace Pulsar\Tests\Unit\Config;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Pulsar\Auth\Middleware\StepUpMiddleware;
use Pulsar\Auth\TwoFactor\RecoveryCodeGenerator;
use Pulsar\Auth\TwoFactor\TotpGenerator;
use Pulsar\Auth\TwoFactor\TotpVerifier;
use Pulsar\Config\Exception\ConfigException;
use Pulsar\Config\TwoFactorConfig;
use ReflectionClass;

use function json_encode;
use function sprintf;
use function str_repeat;

#[CoversClass(TwoFactorConfig::class)]
final class TwoFactorConfigTest extends TestCase
{
    #[Test]
    public function constructorDefaults(): void
    {
        $config = new TwoFactorConfig();

        self::assertFalse($config->enabled);
        self::assertSame('Pulsar', $config->issuer);
        self::assertSame(6, $config->codeDigits);
        self::assertSame(30, $config->codePeriod);
        self::assertSame(1, $config->verificationWindow);
        self::assertSame(8, $config->recoveryCodeCount);
        self::assertSame(8, $config->recoveryCodeBytes);
        self::assertSame(15, $config->stepUpTimeoutMinutes);
        self::assertSame(2, $config->recoveryCodeAlgorithmVersion);
        self::assertFalse($config->allowInMemory);
    }

    #[Test]
    public function constructorWithCustomValues(): void
    {
        $config = new TwoFactorConfig(
            enabled: true,
            issuer: 'MyApp',
            codeDigits: 8,
            codePeriod: 60,
            verificationWindow: 2,
            recoveryCodeCount: 12,
            recoveryCodeBytes: 4,
            stepUpTimeoutMinutes: 30,
            recoveryCodeAlgorithmVersion: 1,
            allowInMemory: true,
        );

        self::assertTrue($config->enabled);
        self::assertSame('MyApp', $config->issuer);
        self::assertSame(8, $config->codeDigits);
        self::assertSame(60, $config->codePeriod);
        self::assertSame(2, $config->verificationWindow);
        self::assertSame(12, $config->recoveryCodeCount);
        self::assertSame(4, $config->recoveryCodeBytes);
        self::assertSame(30, $config->stepUpTimeoutMinutes);
        self::assertSame(1, $config->recoveryCodeAlgorithmVersion);
        self::assertTrue($config->allowInMemory);
    }

    #[Test]
    public function fromArrayWithEmptyArrayReturnsDefaults(): void
    {
        $config = TwoFactorConfig::fromArray([]);

        self::assertFalse($config->enabled);
        self::assertSame('Pulsar', $config->issuer);
        self::assertSame(6, $config->codeDigits);
        self::assertSame(30, $config->codePeriod);
        self::assertSame(1, $config->verificationWindow);
        self::assertSame(8, $config->recoveryCodeCount);
        self::assertSame(8, $config->recoveryCodeBytes);
        self::assertSame(15, $config->stepUpTimeoutMinutes);
        self::assertSame(2, $config->recoveryCodeAlgorithmVersion);
        self::assertFalse($config->allowInMemory);
    }

    #[Test]
    public function fromArrayWithFullConfig(): void
    {
        $config = TwoFactorConfig::fromArray([
            'enabled' => true,
            'issuer' => 'BankApp',
            'code_digits' => 8,
            'code_period' => 60,
            'verification_window' => 2,
            'recovery_code_count' => 16,
            'recovery_code_bytes' => 4,
            'step_up_timeout_minutes' => 5,
            'recovery_code_algorithm_version' => 1,
            'allow_in_memory' => true,
        ]);

        self::assertTrue($config->enabled);
        self::assertSame('BankApp', $config->issuer);
        self::assertSame(8, $config->codeDigits);
        self::assertSame(60, $config->codePeriod);
        self::assertSame(2, $config->verificationWindow);
        self::assertSame(16, $config->recoveryCodeCount);
        self::assertSame(4, $config->recoveryCodeBytes);
        self::assertSame(5, $config->stepUpTimeoutMinutes);
        self::assertSame(1, $config->recoveryCodeAlgorithmVersion);
        self::assertTrue($config->allowInMemory);
    }

    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function booleanWords(): iterable
    {
        yield 'true' => [true, true];
        yield 'false' => [false, false];
        yield 'one' => [1, true];
        yield 'zero' => [0, false];
        yield '"true"' => ['true', true];
        yield '"false"' => ['false', false];
        yield '"FALSE"' => ['FALSE', false];
        yield '"yes"' => ['yes', true];
        yield '"no"' => ['no', false];
        yield '"on"' => ['on', true];
        yield '"off"' => ['off', false];
        yield '"1"' => ['1', true];
        yield '"0"' => ['0', false];
    }

    /**
     * A flag typed in a config file or read with getenv() is often a word, and
     * `(bool) 'false'` is true.
     */
    #[Test]
    #[DataProvider('booleanWords')]
    public function bothFlagsReadTheWordsEnvHandsOver(mixed $value, bool $expected): void
    {
        self::assertSame($expected, TwoFactorConfig::fromArray(['enabled' => $value])->enabled);
        self::assertSame($expected, TwoFactorConfig::fromArray(['allow_in_memory' => $value])->allowInMemory);
    }

    #[Test]
    public function fromArrayCoercesNumericStringIntegers(): void
    {
        $config = TwoFactorConfig::fromArray([
            'code_digits' => '8',
            'code_period' => ' 60 ',
            'verification_window' => '2',
            'recovery_code_count' => '16',
            'recovery_code_bytes' => '4',
            'step_up_timeout_minutes' => '30',
            'recovery_code_algorithm_version' => '1',
        ]);

        self::assertSame(8, $config->codeDigits);
        self::assertSame(60, $config->codePeriod);
        self::assertSame(2, $config->verificationWindow);
        self::assertSame(16, $config->recoveryCodeCount);
        self::assertSame(4, $config->recoveryCodeBytes);
        self::assertSame(30, $config->stepUpTimeoutMinutes);
        self::assertSame(1, $config->recoveryCodeAlgorithmVersion);
    }

    #[Test]
    public function fromArrayWithNullValues(): void
    {
        $config = TwoFactorConfig::fromArray([
            'enabled' => null,
            'issuer' => null,
            'code_digits' => null,
            'code_period' => null,
            'verification_window' => null,
            'recovery_code_count' => null,
            'recovery_code_bytes' => null,
            'step_up_timeout_minutes' => null,
            'recovery_code_algorithm_version' => null,
            'allow_in_memory' => null,
        ]);

        self::assertEquals(new TwoFactorConfig(), $config);
    }

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function unreadableValues(): iterable
    {
        yield 'enabled as "maybe"' => ['enabled', 'maybe'];
        yield 'enabled as an empty string' => ['enabled', ''];
        yield 'enabled as 2' => ['enabled', 2];
        yield 'enabled as a NUL-terminated word' => ['enabled', "on\0"];
        yield 'allow_in_memory as an array' => ['allow_in_memory', [true]];
        yield 'issuer as an int' => ['issuer', 42];
        yield 'code_digits as a word' => ['code_digits', 'six'];
        yield 'code_digits as a float' => ['code_digits', 8.5];
        yield 'code_digits as a bool' => ['code_digits', true];
        yield 'code_period as a decimal string' => ['code_period', '30.5'];
        yield 'verification_window as an array' => ['verification_window', [1]];
        yield 'recovery_code_count as a word' => ['recovery_code_count', 'many'];
        yield 'recovery_code_bytes as a word' => ['recovery_code_bytes', 'some'];
        yield 'step_up_timeout_minutes as a word' => ['step_up_timeout_minutes', 'long'];
        yield 'recovery_code_algorithm_version as a word' => ['recovery_code_algorithm_version', 'latest'];
    }

    /**
     * A value present but unreadable is a typo, not an absence: it is refused
     * naming its key instead of turning into the default.
     */
    #[Test]
    #[DataProvider('unreadableValues')]
    public function anUnreadableValueIsRefusedNamingItsKey(string $key, mixed $value): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessageIsOrContains('security.auth.two_factor.' . $key);

        (void) TwoFactorConfig::fromArray([$key => $value]);
    }

    #[Test]
    public function fromArrayPreservesExtraKeysSilently(): void
    {
        $config = TwoFactorConfig::fromArray([
            'enabled' => true,
            'unknown_key' => 'should_be_ignored',
            'another_random' => 42,
        ]);

        self::assertTrue($config->enabled);
        self::assertSame('Pulsar', $config->issuer);
        self::assertSame(['unknown_key', 'another_random'], $config->unknownConfigKeys());
    }

    /**
     * @return iterable<string, array{array<string, int|string>, string}>
     */
    public static function outOfRangeValues(): iterable
    {
        yield 'blank issuer' => [['issuer' => ' '], 'issuer'];
        yield 'issuer of a no-break space' => [['issuer' => "\u{00A0}"], 'issuer'];
        yield 'issuer of a zero-width space' => [['issuer' => "\u{200B}"], 'issuer'];
        yield 'issuer holding a colon' => [['issuer' => 'Bank:App'], 'issuer'];
        yield 'issuer holding a newline' => [['issuer' => "Bank\nApp"], 'issuer'];
        yield 'issuer that is not UTF-8' => [['issuer' => "\xff\xfe"], 'issuer'];
        yield 'digits below 6' => [['code_digits' => 5], 'code_digits'];
        yield 'digits above 8' => [['code_digits' => 9], 'code_digits'];
        yield 'period below 15' => [['code_period' => 14], 'code_period'];
        yield 'period above 120' => [['code_period' => 121], 'code_period'];
        yield 'a period that saturates' => [['code_period' => '99999999999999999999'], 'code_period'];
        yield 'negative window' => [['verification_window' => -1], 'verification_window'];
        yield 'window above 2' => [['verification_window' => 3], 'verification_window'];
        yield 'no recovery codes' => [['recovery_code_count' => 0], 'recovery_code_count'];
        yield 'more than 50 recovery codes' => [['recovery_code_count' => 51], 'recovery_code_count'];
        yield '16-byte recovery codes' => [['recovery_code_bytes' => 16], 'recovery_code_bytes'];
        yield 'zero step-up' => [['step_up_timeout_minutes' => 0], 'step_up_timeout_minutes'];
        yield 'step-up above an hour' => [['step_up_timeout_minutes' => 61], 'step_up_timeout_minutes'];
        yield 'version 2 with 4-byte codes' => [['recovery_code_bytes' => 4, 'recovery_code_algorithm_version' => 2], 'recovery_code_algorithm_version'];
        yield 'version 1 with 8-byte codes' => [['recovery_code_algorithm_version' => 1], 'recovery_code_algorithm_version'];
        yield 'version 3' => [['recovery_code_algorithm_version' => 3], 'recovery_code_algorithm_version'];
    }

    /**
     * Refused when the configuration is read, naming the key, rather than when a
     * service first uses the value.
     *
     * @param array<string, int|string> $data
     */
    #[Test]
    #[DataProvider('outOfRangeValues')]
    public function anOutOfRangeValueIsRefusedNamingItsKey(array $data, string $key): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessageIsOrContains('security.auth.two_factor.' . $key);

        (void) TwoFactorConfig::fromArray($data);
    }

    /**
     * @return iterable<string, array{array<string, int|string>, string}>
     */
    public static function outOfRangeArguments(): iterable
    {
        yield 'issuer' => [['issuer' => 'Bank:App'], 'issuer'];
        yield 'digits' => [['codeDigits' => 9], 'code_digits'];
        yield 'period' => [['codePeriod' => 121], 'code_period'];
        yield 'window' => [['verificationWindow' => 3], 'verification_window'];
        yield 'count' => [['recoveryCodeCount' => 0], 'recovery_code_count'];
        yield 'bytes' => [['recoveryCodeBytes' => 16], 'recovery_code_bytes'];
        yield 'step-up' => [['stepUpTimeoutMinutes' => 61], 'step_up_timeout_minutes'];
        yield 'version' => [['recoveryCodeAlgorithmVersion' => 1], 'recovery_code_algorithm_version'];
    }

    /**
     * The constructor is an entry point of its own, used by code that builds the
     * configuration without an array.
     *
     * @param array<string, int|string> $arguments
     */
    #[Test]
    #[DataProvider('outOfRangeArguments')]
    public function theConstructorRefusesWhatFromArrayRefuses(array $arguments, string $key): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessageIsOrContains('security.auth.two_factor.' . $key);

        new ReflectionClass(TwoFactorConfig::class)->newInstanceArgs($arguments);
    }

    /**
     * @return iterable<string, array{array<string, int>}>
     */
    public static function boundaryValues(): iterable
    {
        yield 'lowest' => [['code_digits' => 6, 'code_period' => 15, 'verification_window' => 0, 'recovery_code_count' => 1, 'step_up_timeout_minutes' => 1]];
        yield 'highest' => [['code_digits' => 8, 'code_period' => 120, 'verification_window' => 2, 'recovery_code_count' => 50, 'step_up_timeout_minutes' => 60]];
    }

    /**
     * @param array<string, int> $data
     */
    #[Test]
    #[DataProvider('boundaryValues')]
    public function everyBoundaryIsAccepted(array $data): void
    {
        $config = TwoFactorConfig::fromArray($data);

        self::assertSame($data['code_digits'], $config->codeDigits);
        self::assertSame($data['verification_window'], $config->verificationWindow);
    }

    /**
     * Config sits below Auth, so it restates the TOTP bounds; this pins them equal.
     */
    #[Test]
    public function theTotpBoundsAreTheServicesBounds(): void
    {
        foreach ([
            'code_digits' => [TotpGenerator::MIN_DIGITS, TotpGenerator::MAX_DIGITS],
            'code_period' => [TotpGenerator::MIN_PERIOD, TotpGenerator::MAX_PERIOD],
            'verification_window' => [0, TotpVerifier::MAX_WINDOW],
            'recovery_code_count' => [RecoveryCodeGenerator::MIN_COUNT, RecoveryCodeGenerator::MAX_COUNT],
            'step_up_timeout_minutes' => [StepUpMiddleware::MIN_TIMEOUT_MINUTES, StepUpMiddleware::MAX_TIMEOUT_MINUTES],
        ] as $key => [$lowest, $highest]) {
            (void) TwoFactorConfig::fromArray([$key => $lowest]);
            (void) TwoFactorConfig::fromArray([$key => $highest]);

            foreach ([$lowest - 1, $highest + 1] as $outside) {
                try {
                    (void) TwoFactorConfig::fromArray([$key => $outside]);
                    self::fail(sprintf('%s accepted %d, which the 2FA services refuse', $key, $outside));
                } catch (ConfigException $refused) {
                    self::assertStringContainsString($key, $refused->getMessage());
                }
            }
        }
    }

    /**
     * Config restates TotpGenerator::isLabelPart(); both must give the same verdicts.
     */
    #[Test]
    public function theIssuerRuleIsTheGeneratorsRule(): void
    {
        foreach ([
            'Bank', 'Banque Été', 'Dr. A', str_repeat('a', 128),
            ' ', "\u{00A0}", "\u{200B}", "\u{2800}", "\u{3164}", "\u{FE0F}", "\u{0301}", "\u{202E}Bank",
            'A:B', "A\u{FF1A}B", "A\u{0589}B", "Bank\u{0378}", "Bank\u{E000}", "A\nB", "\xff", '', str_repeat('a', 129),
        ] as $issuer) {
            $accepted = true;

            try {
                (void) TwoFactorConfig::fromArray(['issuer' => $issuer]);
            } catch (ConfigException) {
                $accepted = false;
            }

            self::assertSame(TotpGenerator::isLabelPart($issuer), $accepted, sprintf('verdicts differ for %s', json_encode($issuer)));
        }
    }


    #[Test]
    public function paddedWordsAreRead(): void
    {
        self::assertTrue(TwoFactorConfig::fromArray(['enabled' => ' TRUE '])->enabled);
        self::assertFalse(TwoFactorConfig::fromArray(['allow_in_memory' => "off\n"])->allowInMemory);
    }

    #[Test]
    public function theAlgorithmVersionFollowsTheCodeSizeWhenLeftOut(): void
    {
        foreach ([4, 8] as $bytes) {
            self::assertSame(
                RecoveryCodeGenerator::algorithmVersionFor($bytes),
                TwoFactorConfig::fromArray(['recovery_code_bytes' => $bytes])->recoveryCodeAlgorithmVersion,
            );
            self::assertSame(
                RecoveryCodeGenerator::algorithmVersionFor($bytes),
                new TwoFactorConfig(recoveryCodeBytes: $bytes)->recoveryCodeAlgorithmVersion,
            );
        }
    }

    #[Test]
    public function enablingKeepsEveryOtherValue(): void
    {
        $config = new TwoFactorConfig(issuer: 'BankApp', recoveryCodeBytes: 4);
        $enabled = $config->withEnabled(true);

        self::assertTrue($enabled->enabled);
        self::assertSame('BankApp', $enabled->issuer);
        self::assertSame(4, $enabled->recoveryCodeBytes);
        self::assertSame(1, $enabled->recoveryCodeAlgorithmVersion);
    }
}
