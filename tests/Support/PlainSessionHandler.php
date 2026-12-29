<?php

declare(strict_types=1);

namespace Pulsar\Tests\Support;

use Closure;
use LogicException;
use Override;
use Pulsar\Security\Exception\SecurityException;
use Pulsar\Security\Session\Handler\SessionHandlerInterface;

use function bin2hex;
use function random_bytes;

/**
 * A store of another package: it does what the contract asks, and declares nothing more.
 */
final class PlainSessionHandler implements SessionHandlerInterface
{
    /** @var array<string, string> */
    public array $sessions = [];

    /** Whether the store answers no more. */
    public bool $isDown = false;

    /** Whether the store can be read, and changes nothing. */
    public bool $isReadOnly = false;

    /**
     * @param (Closure(int): (int|false))|null $sweep What gc() does with the lifetime that it is given
     */
    public function __construct(private readonly ?Closure $sweep = null) {}

    /** PHP 8.6 asks for this method and the next, and calls neither where their interfaces are not declared. */
    public function create_sid(): string
    {
        return bin2hex(random_bytes(32));
    }

    public function validateId(string $id): bool
    {
        throw new LogicException("Nobody asks a handler that does not say that it can tell, here for $id.");
    }

    #[Override]
    public function open(string $path, string $name): bool
    {
        return true;
    }

    #[Override]
    public function close(): bool
    {
        return true;
    }

    #[Override]
    public function read(string $id): string|false
    {
        return $this->isDown ? false : $this->sessions[$id] ?? '';
    }

    #[Override]
    public function write(string $id, string $data): bool
    {
        if ($this->isDown || $this->isReadOnly) {
            return false;
        }

        $this->sessions[$id] = $data;

        return true;
    }

    #[Override]
    public function destroy(string $id): bool
    {
        if ($this->isDown || $this->isReadOnly) {
            return false;
        }

        unset($this->sessions[$id]);

        return true;
    }

    #[Override]
    public function gc(int $max_lifetime): int|false
    {
        return $this->sweep !== null ? ($this->sweep)($max_lifetime) : 0;
    }

    #[Override]
    public function supportsConcurrencyControl(): bool
    {
        return false;
    }

    #[Override]
    public function supportsSessionListing(): bool
    {
        return false;
    }

    #[Override]
    public function supportsRevocation(): bool
    {
        return false;
    }

    #[Override]
    public function listSessions(string $userId): array
    {
        throw SecurityException::sessionHandlerNotSupported('session listing', 'plain');
    }

    #[Override]
    public function revokeSession(string $sessionId): bool
    {
        throw SecurityException::sessionHandlerNotSupported('session revocation', 'plain');
    }

    #[Override]
    public function getActiveSessions(string $userId): int
    {
        throw SecurityException::sessionHandlerNotSupported('concurrency control', 'plain');
    }
}
