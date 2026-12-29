<?php

declare(strict_types=1);

namespace Pulsar\Tests\Unit\Support;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Pulsar\Support\ProtocolDigest;

use function base64_encode;
use function bin2hex;

#[CoversClass(ProtocolDigest::class)]
final class ProtocolDigestTest extends TestCase
{
    /**
     * The first example of FIPS 180, and the handshake that RFC 6455 gives as its own (1.3).
     */
    #[Test]
    public function theDigestIsTheOneOfTheStandards(): void
    {
        self::assertSame('a9993e364706816aba3e25717850c26c9cd0d89d', bin2hex(ProtocolDigest::sha1('abc')));
        self::assertSame(
            's3pPLMBiTxaQ9kYGzzhZRbK+xOo=',
            base64_encode(ProtocolDigest::sha1('dGhlIHNhbXBsZSBub25jZQ==258EAFA5-E914-47DA-95CA-C5AB0DC85B11')),
        );
        self::assertSame(
            'ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad',
            bin2hex(ProtocolDigest::sha256('abc')),
        );
    }
}
