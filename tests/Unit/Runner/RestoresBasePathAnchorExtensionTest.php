<?php

declare(strict_types=1);

namespace Pulsar\Tests\Unit\Runner;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Pulsar\Tests\Runner\RestoresBasePathAnchorExtension;
use Pulsar\Tests\Unit\Tooling\Support\PlantsDefectsForGates;

use function sprintf;
use function str_replace;

use const PHP_BINARY;

/**
 * Reproduces the base-path leak in a real child PHPUnit run, with and without the
 * guard: what is verified is when PHPUnit emits its events relative to
 * `setUpBeforeClass()`, `setUp()` and `tearDown()`.
 */
#[CoversNothing]
final class RestoresBasePathAnchorExtensionTest extends TestCase
{
    use PlantsDefectsForGates;

    /** The planted guard that restores before each test only. */
    private const string PREPARATION_ONLY = 'PlantedPreparationOnlyAnchorExtension';

    protected function tearDown(): void
    {
        $this->assertNothingWasLeftBehind();
    }

    #[Test]
    public function aTestThatClearsTheAnchorTakesTheNextTestDownWithIt(): void
    {
        $tree = $this->plantTree('base-path-leak');
        $this->plantTheTests($tree);

        [$status, $output] = $this->runChild($this->plantConfiguration($tree, 'unguarded.xml', null, ['ClearsTheAnchorTest', 'ObservesTheAnchorTest']));

        self::assertNotSame(
            0,
            $status,
            "A test cleared PULSAR_BASE_PATH and the test after it still saw the run's anchor,\n"
            . "so nothing here reproduced the leak and the passes below prove nothing.\n\n" . $output,
        );
        self::assertStringContainsString('the anchor this run started with is gone', $output, 'the child failed for another reason: ' . $output);
    }

    #[Test]
    public function theExtensionPutsTheAnchorBackBeforeTheNextTestPrepares(): void
    {
        $tree = $this->plantTree('base-path-restored');
        $this->plantTheTests($tree);

        [$status, $output] = $this->runChild($this->plantConfiguration(
            $tree,
            'guarded.xml',
            RestoresBasePathAnchorExtension::class,
            ['ClearsTheAnchorTest', 'ObservesTheAnchorBeforeClassTest', 'ObservesTheAnchorTest'],
        ));

        self::assertSame(
            0,
            $status,
            "With the extension registered, a test that clears PULSAR_BASE_PATH must not decide\n"
            . "where the next suite or test resolves its paths.\n\n" . $output,
        );
    }

    /**
     * Restoring before `setUp()` alone leaves `setUpBeforeClass()` of the next
     * class reading whatever the previous class left behind.
     */
    #[Test]
    public function aGuardThatWaitsForTheFirstTestLeavesSetUpBeforeClassExposed(): void
    {
        $tree = $this->plantTree('base-path-before-class');
        $this->plantTheTests($tree);

        [$status, $output] = $this->runChild($this->plantConfiguration(
            $tree,
            'preparation-only.xml',
            self::PREPARATION_ONLY,
            ['ClearsTheAnchorTest', 'ObservesTheAnchorBeforeClassTest'],
        ));

        self::assertNotSame(0, $status, "The before-class read saw the anchor without a suite-level restore.\n\n" . $output);
        self::assertStringContainsString('gone before setUpBeforeClass', $output, 'the child failed for another reason: ' . $output);
    }

    /**
     * Restoring once per class leaves the next test of the same class exposed; the
     * extension restores before each test too.
     */
    #[Test]
    public function aGuardThatRestoresOncePerClassLeavesTheNextTestExposed(): void
    {
        $tree = $this->plantTree('base-path-same-class');
        $this->plantTheTests($tree);

        [$suiteOnly, $output] = $this->runChild($this->plantConfiguration($tree, 'suite-only.xml', 'PlantedSuiteOnlyAnchorExtension', ['ClearsThenObservesInOneClassTest']));
        self::assertNotSame(0, $suiteOnly, "A per-class restore kept the anchor for the next test of the class.\n\n" . $output);
        self::assertStringContainsString('gone for the next test of the same class', $output, 'the child failed for another reason: ' . $output);

        [$guarded, $output] = $this->runChild($this->plantConfiguration($tree, 'guarded-same-class.xml', RestoresBasePathAnchorExtension::class, ['ClearsThenObservesInOneClassTest']));
        self::assertSame(0, $guarded, "The extension let a test take the anchor from the next test of its class.\n\n" . $output);
    }

    /**
     * @return array{int, string}
     */
    private function runChild(string $configuration): array
    {
        [$status, $stdout, $stderr] = $this->runCommand([
            PHP_BINARY,
            $this->repositoryRoot() . '/vendor/phpunit/phpunit/phpunit',
            '-c',
            $configuration,
        ]);

        return [$status, $stdout . $stderr];
    }

    /**
     * The planted classes and the before-test-only guard, written at runtime: a
     * committed fixture that clears a process global would run in the real suite.
     */
    private function plantTheTests(string $tree): void
    {
        $this->plantFile($tree, 'ClearsTheAnchorTest.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            final class ClearsTheAnchorTest extends PHPUnit\Framework\TestCase
            {
                protected function tearDown(): void
                {
                    // Clears a variable the bootstrap owns, on the way out, and stops there.
                    putenv('PULSAR_BASE_PATH');
                }

                public function testItClearsTheAnchorOnTheWayOut(): void
                {
                    self::assertTrue(true);
                }
            }
            PHP);

        $this->plantFile($tree, 'ObservesTheAnchorBeforeClassTest.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            final class ObservesTheAnchorBeforeClassTest extends PHPUnit\Framework\TestCase
            {
                private static false|string $seen = false;

                public static function setUpBeforeClass(): void
                {
                    self::$seen = getenv('PULSAR_BASE_PATH');
                }

                public function testTheAnchorWasThereBeforeTheClassSetUp(): void
                {
                    self::assertNotFalse(self::$seen, 'the anchor was gone before setUpBeforeClass');
                }
            }
            PHP);

        $this->plantFile($tree, 'ObservesTheAnchorTest.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            final class ObservesTheAnchorTest extends PHPUnit\Framework\TestCase
            {
                public function testTheAnchorIsStillWhereTheRunStartedIt(): void
                {
                    self::assertNotFalse(
                        getenv('PULSAR_BASE_PATH'),
                        'the anchor this run started with is gone: the previous test cleared it and '
                        . 'nothing put it back',
                    );
                }
            }
            PHP);

        $this->plantFile($tree, self::PREPARATION_ONLY . '.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            final class PlantedPreparationOnlyAnchorExtension implements PHPUnit\Runner\Extension\Extension
            {
                public function bootstrap(
                    PHPUnit\TextUI\Configuration\Configuration $configuration,
                    PHPUnit\Runner\Extension\Facade $facade,
                    PHPUnit\Runner\Extension\ParameterCollection $parameters,
                ): void {
                    $facade->registerSubscriber(
                        new class (getenv('PULSAR_BASE_PATH')) implements PHPUnit\Event\Test\PreparationStartedSubscriber {
                            public function __construct(private readonly false|string $anchor) {}

                            public function notify(PHPUnit\Event\Test\PreparationStarted $event): void
                            {
                                Pulsar\Tests\Runner\RestoresBasePathAnchorExtension::restore($this->anchor);
                            }
                        },
                    );
                }
            }

            final class PlantedSuiteOnlyAnchorExtension implements PHPUnit\Runner\Extension\Extension
            {
                public function bootstrap(
                    PHPUnit\TextUI\Configuration\Configuration $configuration,
                    PHPUnit\Runner\Extension\Facade $facade,
                    PHPUnit\Runner\Extension\ParameterCollection $parameters,
                ): void {
                    $facade->registerSubscriber(
                        new class (getenv('PULSAR_BASE_PATH')) implements PHPUnit\Event\TestSuite\StartedSubscriber {
                            public function __construct(private readonly false|string $anchor) {}

                            public function notify(PHPUnit\Event\TestSuite\Started $event): void
                            {
                                Pulsar\Tests\Runner\RestoresBasePathAnchorExtension::restore($this->anchor);
                            }
                        },
                    );
                }
            }
            PHP);

        $this->plantFile($tree, 'ClearsThenObservesInOneClassTest.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            final class ClearsThenObservesInOneClassTest extends PHPUnit\Framework\TestCase
            {
                private static bool $cleared = false;

                protected function tearDown(): void
                {
                    if (!self::$cleared) {
                        self::$cleared = true;
                        putenv('PULSAR_BASE_PATH');
                    }
                }

                public function testAClearsTheAnchorOnTheWayOut(): void
                {
                    self::assertTrue(true);
                }

                public function testBStillSeesTheAnchor(): void
                {
                    self::assertNotFalse(getenv('PULSAR_BASE_PATH'), 'the anchor was gone for the next test of the same class');
                }
            }
            PHP);
    }

    /**
     * A child configuration running the named classes in order, with absolute paths
     * because PHPUnit resolves relative ones against the planted file.
     *
     * @param list<string> $classes
     */
    private function plantConfiguration(string $tree, string $name, ?string $extension, array $classes): string
    {
        $root = str_replace('\\', '/', $this->repositoryRoot());
        $planted = str_replace('\\', '/', $tree);

        $bootstrap = $this->plantFile($tree, 'bootstrap.php', sprintf(
            "<?php\n\nrequire '%s/tools/php/bootstrap.php';\nrequire '%s/%s.php';\n",
            $root,
            $planted,
            self::PREPARATION_ONLY,
        ));

        $files = '';

        foreach ($classes as $class) {
            $files .= sprintf("        <file>%s/%s.php</file>\n", $planted, $class);
        }

        return $this->plantFile($tree, $name, sprintf(
            '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<phpunit bootstrap="%s" cacheDirectory="%s/.cache" colors="false" executionOrder="default">' . "\n"
            . "    <testsuites><testsuite name=\"Planted\">\n%s    </testsuite></testsuites>\n"
            . "    %s\n"
            . "</phpunit>\n",
            str_replace('\\', '/', $bootstrap),
            $planted,
            $files,
            $extension === null ? '' : '<extensions><bootstrap class="' . $extension . '"/></extensions>',
        ));
    }
}
