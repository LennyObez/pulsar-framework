<?php

declare(strict_types=1);

namespace Pulsar\Support;

use NoDiscard;
use Pulsar\Api\Api;

use function hash;
use function sha1;

/**
 * The digests that the other end of an exchange lays down. A digest that the framework chooses is a BLAKE2b.
 *
 * @api
 */
#[Api(since: '1.0.0', stability: 'experimental')]
final class ProtocolDigest
{
    /**
     * For the accept key of a WebSocket (RFC 6455, 4.2.2), and the identifiers of an issuer and of its key by which OCSP
     * responders look a certificate up (RFC 6960, 4.1.1). Neither relies on collisions being hard to find.
     *
     * The one place of the framework that computes SHA-1.
     *
     * @return string The 20 bytes of the digest
     */
    #[NoDiscard]
    public static function sha1(string $data): string
    {
        return sha1($data, true);
    }

    /**
     * For the name under which an avatar service knows an address.
     *
     * @return string The 32 bytes of the digest
     */
    #[NoDiscard]
    public static function sha256(string $data): string
    {
        return hash('sha256', $data, true);
    }
}
