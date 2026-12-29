<?php

declare(strict_types=1);

namespace Pulsar\Tests\Unit\DataProtection;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Pulsar\DataProtection\DefaultRetentionPolicy;
use Pulsar\DataProtection\SessionPurge;
use Pulsar\Tests\Support\PlainSessionHandler;

#[CoversClass(SessionPurge::class)]
final class SessionPurgeTest extends TestCase
{
    #[Test]
    public function purgeCallsGcWithRetentionDaysInSeconds(): void
    {
        $given = null;
        $purge = new SessionPurge(new PlainSessionHandler(static function (int $lifetime) use (&$given): int {
            $given = $lifetime;

            return 5;
        }));

        self::assertSame(5, $purge->purge(new DefaultRetentionPolicy('sessions', 30)));
        self::assertSame(30 * 86_400, $given);
    }

    #[Test]
    public function purgeReturnsZeroForIndefiniteRetention(): void
    {
        $purge = new SessionPurge(new PlainSessionHandler(static fn(): int => self::fail('Nothing is erased.')));

        self::assertSame(0, $purge->purge(new DefaultRetentionPolicy('sessions', 0)));
    }

    #[Test]
    public function purgeHandlesGcReturningFalse(): void
    {
        $purge = new SessionPurge(new PlainSessionHandler(static fn(): false => false));

        self::assertSame(0, $purge->purge(new DefaultRetentionPolicy('sessions', 7)));
    }

    #[Test]
    public function countExpiredReturnsZero(): void
    {
        $purge = new SessionPurge(new PlainSessionHandler());

        // Session handlers don't support count-only — always returns 0
        self::assertSame(0, $purge->countExpired(new DefaultRetentionPolicy('sessions', 30)));
    }
}
