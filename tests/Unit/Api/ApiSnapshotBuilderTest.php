<?php

declare(strict_types=1);

namespace Pulsar\Tests\Unit\Api;

use Closure;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Pulsar\Tooling\Api\ApiSnapshotBuilder;

use function array_keys;
use function bin2hex;
use function class_exists;
use function file_put_contents;
use function is_dir;
use function is_file;
use function mkdir;
use function random_bytes;
use function restore_error_handler;
use function rmdir;
use function scandir;
use function set_error_handler;
use function spl_autoload_register;
use function spl_autoload_unregister;
use function str_starts_with;
use function strlen;
use function substr;
use function symlink;
use function sys_get_temp_dir;
use function unlink;

/**
 * The snapshot builder's discovery scope and its key-level difference.
 *
 * Tooling outside the coverage source, hence CoversNothing.
 */
#[CoversNothing]
final class ApiSnapshotBuilderTest extends TestCase
{
    private string $root;

    private string $namespace;

    /** @var Closure(string): void */
    private Closure $autoloader;

    protected function setUp(): void
    {
        $suffix = bin2hex(random_bytes(6));
        $this->root = sys_get_temp_dir() . '/pulsar-snapshot-' . $suffix;
        $this->namespace = 'PulsarSnapshotFixture' . $suffix;

        mkdir($this->root . '/module/src', 0o700, true);
        mkdir($this->root . '/module/tests', 0o700, true);

        file_put_contents(
            $this->root . '/module/src/Shipped.php',
            "<?php\nnamespace {$this->namespace};\n#[\\Pulsar\\Api\\Api(since: '1.0.0')]\nfinal class Shipped {}\n",
        );
        file_put_contents(
            $this->root . '/module/tests/ShippedTest.php',
            "<?php\nnamespace {$this->namespace};\nfinal class ShippedTest {}\n",
        );

        $prefix = $this->namespace . '\\';
        $root = $this->root;
        $this->autoloader = static function (string $class) use ($prefix, $root): void {
            if (!str_starts_with($class, $prefix)) {
                return;
            }

            $name = substr($class, strlen($prefix));

            foreach (['src', 'tests'] as $directory) {
                $file = "{$root}/module/{$directory}/{$name}.php";

                if (is_file($file)) {
                    require $file;

                    return;
                }
            }
        };
        spl_autoload_register($this->autoloader);
    }

    protected function tearDown(): void
    {
        spl_autoload_unregister($this->autoloader);
        self::remove($this->root);
    }

    #[Test]
    public function aTestsDirectoryIsNeverDescendedInto(): void
    {
        $snapshot = new ApiSnapshotBuilder($this->root)->build();

        self::assertArrayHasKey($this->namespace . '\\Shipped', $snapshot['api_classes']);
        self::assertFalse(
            class_exists($this->namespace . '\\ShippedTest', false),
            'Discovery autoloaded a class from a tests/ directory',
        );
    }

    /**
     * No namespace, no type, or a type its file name hides from the autoloader: none is surface.
     */
    #[Test]
    public function aFileDeclaringNoTypeReflectionCanOpenIsSkipped(): void
    {
        $source = $this->root . '/module/src';
        file_put_contents($source . '/Bare.php', "<?php\nfinal class Bare {}\n");
        file_put_contents($source . '/functions.php', "<?php\nnamespace {$this->namespace};\nfunction helper(): void {}\n");
        file_put_contents($source . '/hidden.php', "<?php\nnamespace {$this->namespace};\nfinal class UnderAnotherName {}\n");

        $snapshot = new ApiSnapshotBuilder($this->root)->build();

        self::assertSame([$this->namespace . '\\Shipped'], array_keys($snapshot['api_classes']));
        self::assertSame([], $snapshot['internal_classes']);
    }

    /**
     * A link whose target is gone is listed and cannot be read, for root as for anyone else.
     */
    #[Test]
    #[RequiresOperatingSystemFamily('Linux')]
    public function aFileThatCannotBeReadIsSkipped(): void
    {
        $link = $this->root . '/module/src/Gone.php';
        self::assertTrue(symlink($this->root . '/module/src/Absent.php', $link));

        // file_get_contents() also warns, and failOnWarning would report that instead of the result.
        set_error_handler(static fn(): bool => true);

        try {
            $snapshot = new ApiSnapshotBuilder($this->root)->build();
        } finally {
            restore_error_handler();
            unlink($link);
        }

        self::assertSame([$this->namespace . '\\Shipped'], array_keys($snapshot['api_classes']));
    }

    #[Test]
    public function theDifferenceNamesAddedRemovedAndChangedKeys(): void
    {
        $committed = [
            'api_classes' => ['A' => ['since' => '1.0.0'], 'B' => ['since' => '1.0.0'], 'C' => ['since' => '1.0.0']],
            'internal_classes' => ['I1', 'I2'],
        ];
        $current = [
            'api_classes' => ['A' => ['since' => '1.0.0'], 'C' => ['since' => '1.1.0'], 'D' => ['since' => '1.1.0']],
            'internal_classes' => ['I2', 'I3'],
        ];

        self::assertSame(
            ['added' => ['D', 'internal:I3'], 'removed' => ['B', 'internal:I1'], 'changed' => ['C']],
            ApiSnapshotBuilder::difference($committed, $current),
        );
    }

    #[Test]
    public function identicalSnapshotsHaveNoDifference(): void
    {
        $snapshot = ['api_classes' => ['A' => ['since' => '1.0.0']], 'internal_classes' => ['I1']];

        self::assertSame(
            ['added' => [], 'removed' => [], 'changed' => []],
            ApiSnapshotBuilder::difference($snapshot, $snapshot),
        );
    }

    private static function remove(string $path): void
    {
        if (!is_dir($path)) {
            if (is_file($path)) {
                unlink($path);
            }

            return;
        }

        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::remove($path . '/' . $entry);
            }
        }

        rmdir($path);
    }
}
