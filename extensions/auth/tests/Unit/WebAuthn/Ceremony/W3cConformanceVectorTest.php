<?php

declare(strict_types=1);

namespace Pulsar\Extension\Auth\Tests\Unit\WebAuthn\Ceremony;

use DateTimeImmutable;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Pulsar\Audit\NullAuditLogger;
use Pulsar\Extension\Auth\WebAuthn\Adapter\InMemoryCredentialRepository;
use Pulsar\Extension\Auth\WebAuthn\Attestation\AttestationResult;
use Pulsar\Extension\Auth\WebAuthn\Attestation\AttestationTrustLevel;
use Pulsar\Extension\Auth\WebAuthn\Ceremony\AuthenticationCeremony;
use Pulsar\Extension\Auth\WebAuthn\Ceremony\Challenge;
use Pulsar\Extension\Auth\WebAuthn\Ceremony\RegistrationCeremony;
use Pulsar\Extension\Auth\WebAuthn\Config\WebAuthnConfig;
use Pulsar\Extension\Auth\WebAuthn\Contract\AttestationVerifierInterface;
use Pulsar\Extension\Auth\WebAuthn\Exception\WebAuthnException;
use Pulsar\Extension\Auth\WebAuthn\PublicKey\CredentialSource;
use Throwable;

use function base64_encode;
use function json_encode;
use function rtrim;
use function str_replace;

use const JSON_THROW_ON_ERROR;

/**
 * What a ceremony refuses without a real attestation (ADR-0032): malformed or missing fields, a wrong
 * type, challenge or origin (W3C WebAuthn §7.1, §7.2). Past the challenge check, a case uses a fresh
 * challenge and asserts its own message: a stale one is refused before the origin is read.
 */
#[CoversClass(RegistrationCeremony::class)]
#[CoversClass(AuthenticationCeremony::class)]
final class W3cConformanceVectorTest extends TestCase
{
    private const string CREDENTIAL_ID = 'cred-1';

    private RegistrationCeremony $ceremony;

    private AuthenticationCeremony $authentication;

    protected function setUp(): void
    {
        $config = new WebAuthnConfig(
            rpId: 'example.test',
            rpName: 'Example RP',
            origin: 'https://example.test',
        );

        $this->ceremony = new RegistrationCeremony(
            $config,
            new NoopAttestationVerifier(),
            new InMemoryCredentialRepository(),
            new NullAuditLogger(),
        );

        $credentials = new InMemoryCredentialRepository();
        $credentials->persist(new CredentialSource(
            credentialId: self::CREDENTIAL_ID,
            userId: 'user-1',
            publicKeyPem: '',
            signatureCounter: 0,
            attestationFormat: 'none',
            transports: [],
            discoverable: true,
            aaguid: '',
            createdAt: new DateTimeImmutable(),
        ));

        $this->authentication = new AuthenticationCeremony($config, $credentials, new NullAuditLogger());
    }

    /**
     * Malformed input refused — non-JSON, empty, control bytes.
     *
     * @return iterable<string, array{0: string}>
     */
    public static function malformedCredentialJson(): iterable
    {
        yield 'empty string'         => [''];
        yield 'plain text'           => ['not-json'];
        yield 'truncated JSON'       => ['{"id":'];
        yield 'unclosed quote'       => ['{"id":"abc'];
        yield 'control bytes only'   => ["\x00\x01\x02"];
        yield 'object missing response field' => ['{"id":"abc","type":"public-key"}'];
    }

    #[Test]
    #[DataProvider('malformedCredentialJson')]
    public function malformedCredentialJsonIsRefused(string $credentialJson): void
    {
        $this->expectException(Throwable::class);
        $this->ceremony->verify($credentialJson, 'expected-challenge');
    }

    /**
     * Type-confusion attack: clientDataJSON.type is "webauthn.get"
     * (authentication ceremony) but submitted to registration.verify().
     */
    #[Test]
    public function typeConfusionRegistrationVsAuthenticationIsRefused(): void
    {
        $challenge = self::freshChallenge();

        $this->expectException(WebAuthnException::class);
        $this->expectExceptionMessageIsOrContains("Expected type 'webauthn.create', got 'webauthn.get'");

        $this->ceremony->verify(self::registration('webauthn.get', $challenge, 'https://example.test'), $challenge);
    }

    /**
     * The reverse confusion: a registration response submitted to
     * authentication.verify().
     */
    #[Test]
    public function typeConfusionAuthenticationVsRegistrationIsRefused(): void
    {
        $challenge = self::freshChallenge();

        $this->expectException(WebAuthnException::class);
        $this->expectExceptionMessageIsOrContains("Expected type 'webauthn.get', got 'webauthn.create'");

        $this->authentication->verify(self::assertion('webauthn.create', $challenge, 'https://example.test'), $challenge);
    }

    /**
     * Challenge mismatch: clientDataJSON contains a different challenge
     * than the server expected. Replay defence.
     */
    #[Test]
    public function challengeMismatchIsRefused(): void
    {
        $this->expectException(WebAuthnException::class);
        $this->expectExceptionMessageIsOrContains('The challenge response is invalid');

        $this->ceremony->verify(
            self::registration('webauthn.create', self::freshChallenge(), 'https://example.test'),
            self::freshChallenge(),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function foreignOrigins(): iterable
    {
        yield 'another origin' => ['https://evil.test'];
        // A conforming client serialises the origin in lower case, so a case
        // variant never comes from one and the exact comparison refuses it.
        yield 'case variation' => ['https://EXAMPLE.test'];
        yield 'another port' => ['https://example.test:8443'];
        yield 'plain http' => ['http://example.test'];
        yield 'subdomain' => ['https://login.example.test'];
    }

    /**
     * Origin mismatch: clientDataJSON.origin is not the configured RP
     * origin. Cross-origin / RP-confusion defence.
     */
    #[Test]
    #[DataProvider('foreignOrigins')]
    public function aForeignOriginIsRefusedAtRegistration(string $origin): void
    {
        $challenge = self::freshChallenge();

        $this->expectException(WebAuthnException::class);
        $this->expectExceptionMessageIsOrContains("Origin mismatch: expected 'https://example.test', got '{$origin}'");

        $this->ceremony->verify(self::registration('webauthn.create', $challenge, $origin), $challenge);
    }

    #[Test]
    #[DataProvider('foreignOrigins')]
    public function aForeignOriginIsRefusedAtAuthentication(string $origin): void
    {
        $challenge = self::freshChallenge();

        $this->expectException(WebAuthnException::class);
        $this->expectExceptionMessageIsOrContains("Origin mismatch: expected 'https://example.test', got '{$origin}'");

        $this->authentication->verify(self::assertion('webauthn.get', $challenge, $origin), $challenge);
    }

    private static function freshChallenge(): string
    {
        return Challenge::issue(new DateTimeImmutable());
    }

    private static function registration(string $type, string $challenge, string $origin): string
    {
        return json_encode([
            'id' => self::CREDENTIAL_ID,
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => self::clientData($type, $challenge, $origin),
                'attestationObject' => 'AA',
            ],
        ], JSON_THROW_ON_ERROR);
    }

    private static function assertion(string $type, string $challenge, string $origin): string
    {
        return json_encode([
            'id' => self::b64u(self::CREDENTIAL_ID),
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => self::clientData($type, $challenge, $origin),
                'authenticatorData' => 'AA',
                'signature' => 'AA',
            ],
        ], JSON_THROW_ON_ERROR);
    }

    private static function clientData(string $type, string $challenge, string $origin): string
    {
        return self::b64u(json_encode(['type' => $type, 'challenge' => $challenge, 'origin' => $origin], JSON_THROW_ON_ERROR));
    }

    private static function b64u(string $bytes): string
    {
        return rtrim(str_replace(['+', '/'], ['-', '_'], base64_encode($bytes)), '=');
    }
}

/**
 * @internal No-op AttestationVerifier — the ceremony test reaches the
 * verifyClientData() gate first, so attestation is not exercised.
 */
final readonly class NoopAttestationVerifier implements AttestationVerifierInterface
{
    #[Override]
    public function verify(string $format, string $attestationObject, string $clientDataJson): AttestationResult
    {
        return new AttestationResult(
            verified: true,
            format: $format,
            trustLevel: AttestationTrustLevel::Basic,
            aaguid: '',
        );
    }

    #[Override]
    public function isFormatAllowed(string $format): bool
    {
        return true;
    }

    #[Override]
    public function allowedFormats(): array
    {
        return ['none', 'packed', 'fido-u2f', 'android-key', 'android-safetynet', 'apple', 'tpm'];
    }
}
