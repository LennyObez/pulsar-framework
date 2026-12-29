<?php

declare(strict_types=1);

namespace Pulsar\Tests\Unit\Tooling;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Pulsar\Tests\Support\Gates\GuardsGate;
use Pulsar\Tests\Unit\Tooling\Support\InvokesShellGate;
use Pulsar\Tests\Unit\Tooling\Support\PlantsDefectsForGates;

use function chmod;
use function getenv;
use function str_repeat;

use const PATH_SEPARATOR;

/**
 * Guards the step that runs one part of the suite with coverage: it passes on what PHPUnit answers, and says which test was
 * running. PHPUnit and `sudo` are programs of the test here, put before the real ones in the PATH.
 */
#[CoversNothing]
#[GuardsGate(gate: 'tools/ci/run-coverage-part.sh', plants: 'a part of the suite in which a test fails')]
final class CoveragePartGateTest extends TestCase
{
    use InvokesShellGate;
    use PlantsDefectsForGates;

    private const string SCRIPT = __DIR__ . '/../../../tools/ci/run-coverage-part.sh';

    protected function tearDown(): void
    {
        $this->assertNothingWasLeftBehind();
    }

    #[Test]
    public function itFailsWithThePartThatFails(): void
    {
        [$status, $stdout] = $this->runPart(answer: 7);

        self::assertSame(7, $status, 'A part whose tests fail leaves the job green, and its lines count as covered.');
        self::assertStringContainsString('1) SomeTest::itFails', $stdout, 'what PHPUnit said is shown');
        self::assertStringContainsString('Part 3 ended with 7', $stdout);
        self::assertStringContainsString('Test Prepared (SomeTest::itFails)', $stdout, 'and which test was running');
    }

    #[Test]
    public function itPassesWithThePartThatPasses(): void
    {
        [$status, $stdout] = $this->runPart(answer: 0);

        self::assertSame(0, $status, $stdout);
        self::assertStringContainsString('Coverage part 3 of 24', $stdout);
        self::assertStringNotContainsString('ended with', $stdout);
    }

    /**
     * A test may write past PHPUnit, in one line of any length: the agent that reads the log would not come back from it.
     */
    #[Test]
    public function itShowsNoLongLine(): void
    {
        [$status, $stdout] = $this->runPart(answer: 0, says: str_repeat('A', 100_000));

        self::assertSame(0, $status, $stdout);
        self::assertStringContainsString("\n" . str_repeat('A', 2_000) . "\n", $stdout);
    }

    /**
     * @return array{0: int, 1: string, 2: string} exit code, stdout, stderr
     */
    private function runPart(int $answer, string $says = '1) SomeTest::itFails'): array
    {
        $bash = $this->bashBinary();

        if ($bash === null) {
            self::markTestSkipped('No POSIX shell found (set PULSAR_BASH to one): the step runs on Linux, where this test does execute.');
        }

        $tree = $this->plantTree('coverage-part');
        $this->plantFile($tree, 'build/coverage/part3.txt', "SomeTest::itFails\n");
        $this->plantFile($tree, 'build/coverage/events-3.txt', "Test Prepared (SomeTest::itFails)\n");

        foreach (['php' => "echo '$says'\nexit $answer\n",'sudo' => "cat > /dev/null < /dev/null\n"] as $program => $code) {
            chmod($this->plantFile($tree, "bin/$program", "#!/usr/bin/env bash\n$code"), 0o700);
        }

        return $this->runShellGate($bash, self::SCRIPT, $tree, ['PATH' => $tree . '/bin' . PATH_SEPARATOR . (string) getenv('PATH')], '3', '24');
    }
}
