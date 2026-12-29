<?php

declare(strict_types=1);

namespace Pulsar\Security\Session\Handler;

use Override;
use Pulsar\Api\Api;
use Random\RandomException;

use function bin2hex;
use function in_array;
use function random_bytes;

/**
 * The methods that PHP asks of every session handler, the newest ones, for a handler that has nothing better: PHP 8.6
 * warns about a class without them, and PHP 9 refuses it.
 *
 * The class declares `\SessionIdInterface` and `\SessionUpdateTimestampHandlerInterface` too: PHP only calls the methods
 * of a handler that does.
 *
 * @phpstan-require-implements SessionHandlerInterface
 *
 * @api
 */
#[Api(since: '1.0.0', stability: 'experimental')]
trait SessionHandlerDefaults
{
    /**
     * 64 hexadecimal digits, as {@see \Pulsar\Security\Session\SessionManager} makes them.
     *
     * @throws RandomException
     */
    #[Override]
    public function create_sid(): string
    {
        return bin2hex(random_bytes(32));
    }

    /**
     * Whether the store knows the session. In strict mode, PHP gives another identifier to whoever comes with one that
     * it does not know: a visitor cannot choose the identifier of a session. A store that does not answer knows none.
     */
    #[Override]
    public function validateId(string $id): bool
    {
        return !in_array($this->read($id), ['', false], true);
    }

    /**
     * PHP calls it in the place of write() when nothing has changed in the session, which must not expire for that.
     */
    #[Override]
    public function updateTimestamp(string $id, string $data): bool
    {
        return $this->write($id, $data);
    }
}
