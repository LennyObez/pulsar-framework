<?php

declare(strict_types=1);

namespace Pulsar\Tests\Unit\Security\Session\Handler;

use InvalidArgumentException;
use Override;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Pulsar\Cloud\Azure\CosmosDbSessionHandler;
use Pulsar\Cloud\Gcp\FirestoreSessionHandler;
use Pulsar\Security\Exception\SecurityException;
use Pulsar\Security\Session\Handler\ArrayHandler;
use Pulsar\Security\Session\Handler\CookieHandler;
use Pulsar\Security\Session\Handler\DatabaseHandler;
use Pulsar\Security\Session\Handler\FileHandler;
use Pulsar\Security\Session\Handler\RedisHandler;
use Pulsar\Security\Session\Handler\SessionHandlerDefaults;
use Pulsar\Security\Session\Handler\SessionHandlerInterface;
use Pulsar\Tests\Support\FilesystemTestCase;
use SessionIdInterface;
use SessionUpdateTimestampHandlerInterface;

use function class_implements;
use function str_repeat;

/**
 * PHP asks a session handler for an identifier, and whether it knows the one that a visitor brings.
 */
#[CoversTrait(SessionHandlerDefaults::class)]
#[CoversClass(ArrayHandler::class)]
#[CoversClass(DatabaseHandler::class)]
#[CoversClass(FileHandler::class)]
final class SessionHandlerDefaultsTest extends FilesystemTestCase
{
    /**
     * PHP calls these methods on a class that declares the two interfaces, and warns about one that has no such method.
     *
     * @param class-string $handler
     */
    #[Test]
    #[DataProvider('handlers')]
    public function everyHandlerAnswersWhatPhpAsks(string $handler): void
    {
        $interfaces = class_implements($handler);

        self::assertIsArray($interfaces);
        self::assertContains(SessionIdInterface::class, $interfaces);
        self::assertContains(SessionUpdateTimestampHandlerInterface::class, $interfaces);
    }

    /**
     * @return iterable<string, array{class-string}>
     */
    public static function handlers(): iterable
    {
        yield 'memory' => [ArrayHandler::class];
        yield 'cookie' => [CookieHandler::class];
        yield 'database' => [DatabaseHandler::class];
        yield 'files' => [FileHandler::class];
        yield 'Redis' => [RedisHandler::class];
        yield 'Cosmos DB' => [CosmosDbSessionHandler::class];
        yield 'Firestore' => [FirestoreSessionHandler::class];
    }

    #[Test]
    public function aHandlerKnowsTheSessionsThatItHolds(): void
    {
        foreach ($this->stores() as $name => $handler) {
            self::assertInstanceOf(SessionIdInterface::class, $handler);
            self::assertInstanceOf(SessionUpdateTimestampHandlerInterface::class, $handler);
            $handler->open($this->tempDirectory, 'session');
            $id = $handler->create_sid();

            self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $id, $name);
            self::assertNotSame($id, $handler->create_sid(), $name);
            self::assertFalse($handler->validateId($id), "{$name}: nobody has written this session yet");

            // A session in which nothing is kept is a session all the same.
            self::assertTrue($handler->write($id, ''), $name);
            self::assertTrue($handler->validateId($id), $name);

            self::assertTrue($handler->updateTimestamp($id, 'user|i:1;'), $name);
            self::assertSame('user|i:1;', $handler->read($id), $name);
            self::assertFalse($handler->validateId(str_repeat('0', 64)), $name);

            $handler->destroy($id);
            self::assertFalse($handler->validateId($id), $name);
        }
    }

    /**
     * An identifier becomes the name of a file: PHP is told that it is unknown, and no path is made of it.
     */
    #[Test]
    public function anIdentifierThatNamesAPathIsUnknown(): void
    {
        $handler = new FileHandler($this->tempDirectory);
        $handler->open('', 'session');

        foreach (['', '../secret', "abc\n", 'ABC', "ab\0c"] as $id) {
            self::assertFalse($handler->validateId($id));

            try {
                $handler->read($id);
                self::fail('A path was made of it.');
            } catch (InvalidArgumentException) {
                // Refused.
            }
        }
    }

    /**
     * A handler of an application that has nothing better takes the trait as it is.
     */
    #[Test]
    public function byDefaultASessionIsKnownByWhatItHolds(): void
    {
        $handler = new class implements SessionHandlerInterface, SessionIdInterface, SessionUpdateTimestampHandlerInterface {
            use SessionHandlerDefaults;

            private string $text = '';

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
                return $id === 'away' ? false : $this->text;
            }

            #[Override]
            public function write(string $id, string $data): bool
            {
                $this->text = $data;

                return true;
            }

            #[Override]
            public function destroy(string $id): bool
            {
                return true;
            }

            #[Override]
            public function gc(int $max_lifetime): int
            {
                return 0;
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
                throw SecurityException::sessionHandlerNotSupported('session listing', 'test');
            }

            #[Override]
            public function revokeSession(string $sessionId): bool
            {
                throw SecurityException::sessionHandlerNotSupported('session revocation', 'test');
            }

            #[Override]
            public function getActiveSessions(string $userId): int
            {
                throw SecurityException::sessionHandlerNotSupported('concurrency control', 'test');
            }
        };

        self::assertFalse($handler->validateId('a'));
        self::assertTrue($handler->updateTimestamp('a', 'text'));
        self::assertTrue($handler->validateId('a'));
        self::assertFalse($handler->validateId('away'), 'a store that does not answer knows nobody');
    }

    /**
     * @return array<string, SessionHandlerInterface>
     */
    private function stores(): array
    {
        $database = new PDO('sqlite::memory:');
        $database->exec(
            'CREATE TABLE sessions (id TEXT PRIMARY KEY, user_id TEXT, data TEXT, ip_address TEXT, user_agent TEXT, '
                . 'last_activity INTEGER, created_at INTEGER)',
        );

        return [
            'memory' => new ArrayHandler(),
            'files' => new FileHandler($this->tempDirectory),
            'database' => new DatabaseHandler($database),
        ];
    }
}
