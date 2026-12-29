<?php

declare(strict_types=1);

namespace Pulsar\Tests\Unit\Tooling;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Pulsar\Tests\Support\Gates\GuardsGate;
use Pulsar\Tests\Unit\Tooling\Support\PlantsDefectsForGates;

/**
 * Plants what `composer files:compile` refuses: a template that PHP comments on, and a file that it cannot read.
 */
#[GuardsGate(gate: 'composer files:compile', plants: 'a template without a namespace that imports a function, and a file with a syntax error')]
final class EveryFileCompilesGateTest extends TestCase
{
    use PlantsDefectsForGates;

    private const string SCRIPT = 'tools/ci/assert-every-file-compiles.php';

    protected function tearDown(): void
    {
        $this->assertNothingWasLeftBehind();
    }

    #[Test]
    public function filesThatCompileInSilenceAreAcceptedAndNoneIsRun(): void
    {
        $tree = $this->plantTree('compile-silent');
        $this->plantFile($tree, 'settings.php', "<?php\n\nthrow new LogicException('A file was run.');\n");
        $this->plantFile($tree, 'mail.pulse.php', "<?php /** @var string \$name */ ?>\n<p><?= \$name ?></p>\n");
        // Files that are wrong on purpose live among the tests, and those of others in vendor.
        $this->plantFile($tree, 'tests/broken.php', "<?php\n\n\$a = ;\n");
        $this->plantFile($tree, 'vendor/broken.php', "<?php\n\n\$a = ;\n");
        $this->plantFile($tree, '.hidden/broken.php', "<?php\n\n\$a = ;\n");
        // A hidden file is part of the package all the same.
        $this->plantFile($tree, '.settings.dist.php', "<?php\n\nreturn [];\n");

        [$status, $stdout, $stderr] = $this->runGate([self::SCRIPT, $tree]);

        self::assertSame(0, $status, $stdout . $stderr);
        self::assertStringContainsString('OK: 3 files compile on PHP ', $stdout);
    }

    #[Test]
    public function aTemplateThatPhpCommentsOnIsRefused(): void
    {
        $tree = $this->plantTree('compile-loud');
        $this->plantFile($tree, 'mail.pulse.php', "<?php\n\nuse function htmlspecialchars;\n?>\n<p><?= htmlspecialchars('a') ?></p>\n");

        [$status, $stdout, $stderr] = $this->runGate([self::SCRIPT, $tree]);

        self::assertSame(1, $status, $stdout . $stderr);
        self::assertStringContainsString("The use statement with non-compound name 'htmlspecialchars' has no effect", $stderr);
        self::assertStringContainsString('mail.pulse.php on line 3', $stderr);
    }

    #[Test]
    public function aFileWithASyntaxErrorIsRefusedAndHidesNoOther(): void
    {
        $tree = $this->plantTree('compile-broken');
        $this->plantFile($tree, 'a.php', "<?php\n\n\$a = ;\n");
        $this->plantFile($tree, 'b.php', "<?php\n\n\$b = ;\n");

        [$status, $stdout, $stderr] = $this->runGate([self::SCRIPT, $tree]);

        self::assertSame(1, $status, $stdout . $stderr);
        self::assertStringContainsString('a.php on line 3', $stderr);
        self::assertStringContainsString('b.php on line 3', $stderr);
    }

    /**
     * The files of a scaffolding pack parse once its installer has filled them in: the package is judged with them.
     */
    #[Test]
    public function thePackageCompilesWithItsPacksFilledIn(): void
    {
        [$status, $stdout, $stderr] = $this->runGate([self::SCRIPT]);

        self::assertSame(0, $status, $stdout . $stderr);
    }

    /**
     * A folder without a PHP file, and one that does not exist, are no success.
     */
    #[Test]
    public function aRunThatJudgedNothingIsNoSuccess(): void
    {
        $tree = $this->plantTree('compile-nothing');

        self::assertSame(2, $this->runGate([self::SCRIPT, $tree])[0]);
        self::assertSame(2, $this->runGate([self::SCRIPT, $tree . '/missing'])[0]);
    }
}
