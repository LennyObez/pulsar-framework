<?php

declare(strict_types=1);

namespace Pulsar\Tests\Unit\Tooling;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Pulsar\Tests\Support\Gates\GuardsGate;
use Pulsar\Tests\Unit\Tooling\Support\PlantsDefectsForGates;

/**
 * Plants what `composer classes:load` refuses: a declaration that PHP comments on, and a class that does not load.
 */
#[GuardsGate(gate: 'composer classes:load', plants: 'a class whose method PHP deprecates when the class is declared, and a class whose parent the framework does not have')]
final class ClassesLoadSilentlyGateTest extends TestCase
{
    use PlantsDefectsForGates;

    private const string SCRIPT = 'tools/ci/assert-classes-load-silently.php';

    private const string SILENT = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace PulsarGateProbe;

        enum Colour: string
        {
            case Blue = 'blue';
        }

        interface Counts extends \Countable {}

        trait CountsNothing
        {
            public function count(): int
            {
                return 0;
            }
        }

        final readonly class Silent implements Counts
        {
            use CountsNothing;

            public function name(): string
            {
                return Colour::class . (new class {})::class;
            }
        }
        PHP;

    /** PHP deprecates a method whose return type it cannot match with the one of the interface. */
    private const string LOUD = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace PulsarGateProbe;

        final class Loud implements \Countable
        {
            public function count()
            {
                return 0;
            }
        }
        PHP;

    protected function tearDown(): void
    {
        $this->assertNothingWasLeftBehind();
    }

    #[Test]
    public function classesThatLoadInSilenceAreAccepted(): void
    {
        $tree = $this->plantTree('load-silent');
        $this->plantFile($tree, 'Silent.php', self::SILENT);
        $this->plantFile($tree, 'functions.php', "<?php\n\nreturn ['no class here'];\n");

        [$status, $stdout, $stderr] = $this->runGate([self::SCRIPT, $tree]);

        self::assertSame(0, $status, $stdout . $stderr);
        self::assertStringContainsString('OK: 4 classes load on PHP ', $stdout);
    }

    #[Test]
    public function whatPhpSaysOfADeclarationIsRefused(): void
    {
        $tree = $this->plantTree('load-loud');
        $this->plantFile($tree, 'Silent.php', self::SILENT);
        $this->plantFile($tree, 'Loud.php', self::LOUD);

        [$status, $stdout, $stderr] = $this->runGate([self::SCRIPT, $tree]);

        self::assertSame(1, $status, $stdout . $stderr);
        self::assertStringContainsString('Loud.php:9 ', $stderr);
        self::assertStringContainsString('PulsarGateProbe\Loud::count()', $stderr);
    }

    /**
     * A migration declares a class without a name and returns an object of it.
     */
    #[Test]
    public function aFileThatReturnsAnObjectIsLoadedToo(): void
    {
        $tree = $this->plantTree('load-migration');
        $this->plantFile($tree, '20270101000001_count.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            return new class implements \Countable {
                public function count()
                {
                    return 0;
                }
            };
            PHP);

        [$status, $stdout, $stderr] = $this->runGate([self::SCRIPT, $tree]);

        self::assertSame(1, $status, $stdout . $stderr);
        self::assertStringContainsString('20270101000001_count.php:6 ', $stderr);
    }

    /**
     * What the framework lacks is a finding. What a package gives that is not installed is only named, with the
     * classes that stand on it.
     */
    #[Test]
    public function aMissingParentIsAFindingOnlyWhenTheFrameworkShouldHaveIt(): void
    {
        $tree = $this->plantTree('load-guest');
        $this->plantFile($tree, 'Silent.php', self::SILENT);
        $this->plantFile($tree, 'Guest.php', "<?php\n\nnamespace PulsarGateProbe;\n\nclass Guest extends \\Elsewhere\\Host {}\n");
        $this->plantFile($tree, 'Friend.php', "<?php\n\nnamespace PulsarGateProbe;\n\nclass Friend extends Guest {}\n");

        [$status, $stdout, $stderr] = $this->runGate([self::SCRIPT, $tree]);

        self::assertSame(0, $status, $stdout . $stderr);
        self::assertStringContainsString('2 class(es) need Elsewhere\Host', $stdout);
        self::assertStringContainsString('OK: 4 classes', $stdout);

        $this->plantFile($tree, 'Orphan.php', "<?php\n\nnamespace PulsarGateProbe;\n\nclass Orphan extends \\Pulsar\\Nowhere\\Base {}\n");

        [$status, $stdout, $stderr] = $this->runGate([self::SCRIPT, $tree]);

        self::assertSame(1, $status, $stdout . $stderr);
        self::assertStringContainsString('PulsarGateProbe\Orphan does not load: Class "Pulsar\Nowhere\Base" not found', $stderr);
    }

    /**
     * A folder without a class, one that does not exist, and one where nothing could be loaded are no success.
     */
    #[Test]
    public function aRunThatJudgedNothingIsNoSuccess(): void
    {
        $tree = $this->plantTree('load-nothing');

        self::assertSame(2, $this->runGate([self::SCRIPT, $tree])[0]);
        self::assertSame(2, $this->runGate([self::SCRIPT, $tree . '/missing'])[0]);

        $this->plantFile($tree, 'Guest.php', "<?php\n\nnamespace PulsarGateProbe;\n\nclass Guest extends \\Elsewhere\\Host {}\n");

        self::assertSame(2, $this->runGate([self::SCRIPT, $tree])[0]);
    }
}
