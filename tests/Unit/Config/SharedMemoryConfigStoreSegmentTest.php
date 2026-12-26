<?php

declare(strict_types=1);

namespace Pulsar\Tests\Unit\Config;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Pulsar\Config\SharedMemoryConfigStore;
use ReflectionProperty;

use function pack;
use function shmop_open;
use function shmop_write;
use function str_repeat;
use function uniqid;

/**
 * A segment too short for a header and a signature holds no configuration: null, as read() documents.
 */
#[CoversClass(SharedMemoryConfigStore::class)]
#[RequiresPhpExtension('shmop')]
final class SharedMemoryConfigStoreSegmentTest extends TestCase
{
    /**
     * @return iterable<string, array{int}>
     */
    public static function sizesTooShort(): iterable
    {
        yield 'shorter than the header' => [2];
        yield 'a header alone' => [4];
        yield 'one byte short of the signature' => [35];
    }

    #[Test]
    #[DataProvider('sizesTooShort')]
    public function aSegmentTooShortReadsAsNull(int $size): void
    {
        $store = new SharedMemoryConfigStore(hmacKey: str_repeat('k', 32), projectId: 'test_short_' . uniqid());
        $key = new ReflectionProperty($store, 'shmKey')->getValue($store);
        self::assertIsInt($key);
        $segment = shmop_open($key, 'c', 0o600, $size);
        self::assertNotFalse($segment);

        try {
            if ($size >= 4) {
                shmop_write($segment, pack('N', 1), 0);
            }

            self::assertNull($store->read());
        } finally {
            $store->delete();
        }
    }
}
