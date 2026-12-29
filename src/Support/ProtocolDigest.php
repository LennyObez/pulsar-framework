<?php

declare(strict_types=1);

namespace Pulsar\Support;

use NoDiscard;
use Pulsar\Api\Api;

use function sha1;

/**
 * SHA-1, for the protocols whose other end reads nothing else: the accept key of a WebSocket (RFC 6455, 4.2.2), and the
 * identifiers of an issuer and of its key by which OCSP responders look a certificate up (RFC 6960, 4.1.1). Neither
 * relies on collisions being hard to find.
 *
 * The one place of the framework that computes it. Whatever is not laid down elsewhere takes SHA-256, or BLAKE2b.
 * @api
 */
#[Api(since: '1.0.0', stability: 'experimental')]
final class ProtocolDigest
{
    /**
     * @return string The 20 bytes of the digest
     */
    #[NoDiscard]
    public static function sha1(string $data): string
    {
        return sha1($data, true);
    }
}
