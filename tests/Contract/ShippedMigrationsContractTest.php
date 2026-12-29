<?php

declare(strict_types=1);

namespace Pulsar\Tests\Contract;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Pulsar\Database\ConnectionInterface;
use Pulsar\Database\Driver;
use Pulsar\Database\Introspection\DatabaseIntrospector;
use Pulsar\Database\Introspection\TableInfo;
use Pulsar\Database\Migration\MigrationRepository;
use Pulsar\Database\Migration\MigrationRunner;

use function array_keys;
use function array_map;
use function array_reverse;
use function basename;
use function bin2hex;
use function count;
use function dirname;
use function glob;
use function random_bytes;
use function strval;

/**
 * The tables of every extension that ships some, created and taken back on every engine, as `migrate:run` and
 * `migrate:rollback` do it. Each case has a database of its own, since the tables bear the names that they have everywhere.
 */
final class ShippedMigrationsContractTest extends TestCase
{
    private const string TABLE_OF_THE_RUNNER = 'probe_migrations';

    private ?ConnectionInterface $server = null;

    private string $database = '';

    protected function tearDown(): void
    {
        $this->server?->execute(
            "DROP DATABASE IF EXISTS $this->database" . ($this->server->driver() === Driver::PostgreSQL ? ' WITH (FORCE)' : ''),
        );
        $this->server = null;
    }

    /**
     * @return iterable<string, array{Driver, string, string}>
     */
    public static function extensions(): iterable
    {
        $root = dirname(__DIR__, 2) . '/extensions';

        foreach ([...glob("$root/*/src/Migration") ?: [], ...glob("$root/*/*/src/Migration") ?: []] as $folder) {
            $name = basename(dirname($folder, 2));

            foreach (new MigrationRepository($folder)->discover() === [] ? [] : DatabaseEngine::all() as $driver) {
                yield "$name on $driver->value" => [$driver, $name, $folder];
            }
        }
    }

    #[Test]
    #[DataProvider('extensions')]
    public function theTablesOfAnExtensionComeAndGo(Driver $driver, string $name, string $folder): void
    {
        $connection = $this->emptyDatabase($driver);
        // The accounts are the application's: what an extension keeps for each of them refers to that table.
        $connection->execute('CREATE TABLE auth_users (id VARCHAR(36) NOT NULL PRIMARY KEY)');
        $repository = new MigrationRepository(["ext:$name" => $folder]);
        $runner = new MigrationRunner($connection, $repository, self::TABLE_OF_THE_RUNNER);
        $versions = array_map(strval(...), array_keys($repository->discover()));

        self::assertSame($versions, $runner->runPending());
        self::assertGreaterThan(2, count(self::tablesOf($connection)));
        self::assertSame([], $runner->runPending(), 'a second run finds nothing to do');
        self::assertSame(array_reverse($versions), $runner->rollbackLastBatch());
        self::assertSame(['auth_users', self::TABLE_OF_THE_RUNNER], self::tablesOf($connection));
    }

    private function emptyDatabase(Driver $driver): ConnectionInterface
    {
        if (!DatabaseEngine::isConfigured($driver)) {
            self::markTestSkipped(DatabaseEngine::absenceReason($driver));
        }

        if ($driver === Driver::SQLite) {
            return DatabaseEngine::connect($driver);
        }

        $server = DatabaseEngine::connect($driver);
        $this->database = 'probe_shipped_' . bin2hex(random_bytes(6));
        $server->execute("CREATE DATABASE $this->database");
        $this->server = $server;

        return DatabaseEngine::connect($driver, $this->database);
    }

    /**
     * @return list<string>
     */
    private static function tablesOf(ConnectionInterface $connection): array
    {
        return array_map(static fn(TableInfo $table): string => $table->name, new DatabaseIntrospector($connection)->tables());
    }
}
