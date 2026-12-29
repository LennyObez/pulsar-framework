<?php

declare(strict_types=1);

namespace Pulsar\Tests\Unit\Tooling;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Pulsar\Tests\Support\Gates\GuardsGate;
use Pulsar\Tests\Unit\Tooling\Support\InvokesCiScript;

use function bin2hex;
use function chmod;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function is_dir;
use function is_file;
use function is_readable;
use function json_decode;
use function json_encode;
use function random_bytes;
use function rmdir;
use function str_contains;
use function sys_get_temp_dir;
use function unlink;
use function var_export;

use const JSON_THROW_ON_ERROR;

/**
 * Guards the gate that blocks a slow pull request: plants a regression, a baseline that is untrustworthy,
 * unmatched or missing, a benchmark that cannot run, and an honest run. Baselines are a real run scaled,
 * so a renamed benchmark breaks this test.
 */
#[CoversNothing]
#[GuardsGate(gate: 'benchmarks/Comparative/RunBenchmarks.php', plants: 'a benchmark regressing past the 5% threshold, a malformed baseline entry, a baseline that matches no benchmark, a baseline path that does not exist, and a benchmark the code under comparison cannot run')]
final class ComparativeBenchmarkGateTest extends TestCase
{
    use InvokesCiScript;

    private const string SCRIPT = __DIR__ . '/../../../benchmarks/Comparative/RunBenchmarks.php';

    /** @var list<string> */
    private array $written = [];

    protected function tearDown(): void
    {
        foreach ($this->written as $path) {
            if (is_file($path)) {
                unlink($path);
            } elseif (is_dir($path)) {
                rmdir($path);
            }
        }

        $this->written = [];
    }

    /**
     * The planted defect: today's code, measured against a baseline it cannot meet.
     *
     * Scaling the recorded baseline up by ten is a 90% regression in the gate's
     * arithmetic — the shape of a change that adds a database round trip to route
     * matching, and eighteen times the 5% threshold.
     */
    #[Test]
    public function itFailsWhenABenchmarkRegressesPastTheThreshold(): void
    {
        $baseline = $this->baselineScaledBy(10.0);

        [$status, $stdout] = $this->runGate('--baseline=' . $baseline, '--threshold=5');

        self::assertSame(
            1,
            $status,
            'RunBenchmarks.php reported success against a baseline every benchmark missed by 90%. '
            . 'What ships on that silence: a change that makes routing, rendering or JSON encoding '
            . 'an order of magnitude slower merging with a green performance check, in a framework '
            . 'whose stated reason to exist is measurable performance leadership.',
        );
        self::assertStringContainsString('REGRESSIONS DETECTED', $stdout);
        self::assertStringContainsString('slower', $stdout);
    }

    /**
     * A baseline that cannot be read is not a baseline that was met.
     *
     * An entry with no numeric ops_per_sec is refused before the arithmetic, where a
     * comparison against null passes whatever the regression.
     */
    #[Test]
    public function itFailsOnABaselineItCannotTrustRatherThanComparingAgainstNothing(): void
    {
        $baseline = sys_get_temp_dir() . '/pulsar-baseline-' . bin2hex(random_bytes(6)) . '.json';
        $this->written[] = $baseline;
        file_put_contents($baseline, '{"hello_world": {"operations": 1234}}');

        [$status, $stdout, $stderr] = $this->runGate('--baseline=' . $baseline, '--threshold=5');

        self::assertNotSame(
            0,
            $status,
            'RunBenchmarks.php accepted a baseline with no measurement in it. What ships on that '
            . 'silence: a corrupt or half-written baseline read as "nothing to compare", and every '
            . 'regression after it waved through by a file that says nothing at all.',
        );
        self::assertStringContainsString('ops_per_sec', $stdout . $stderr);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function documentsThatAreNoBaseline(): iterable
    {
        yield 'a bare figure' => ['1234', 'did not decode to a benchmark map'];
        yield 'a list' => ['[{"ops_per_sec": 1234}]', 'has a non-string benchmark name'];
        yield 'a benchmark without its unit' => ['{"hello_world": 1234}', 'has no numeric ops_per_sec'];
        yield 'a figure in words' => ['{"hello_world": {"ops_per_sec": "fast"}}', 'has no numeric ops_per_sec'];
    }

    /**
     * The refusal says what is wrong with the document, before anything in it reaches the arithmetic.
     */
    #[Test]
    #[DataProvider('documentsThatAreNoBaseline')]
    public function itRefusesADocumentThatIsNoBaseline(string $document, string $reason): void
    {
        [$status, $stdout, $stderr] = $this->runGate('--baseline=' . $this->write($document), '--threshold=5');

        self::assertNotSame(0, $status, $stdout . $stderr);
        self::assertStringContainsString($reason, $stdout . $stderr);
    }

    /**
     * Root reads a file of mode 000, and then any run beats one operation per second.
     */
    #[Test]
    public function itRefusesABaselineItCannotRead(): void
    {
        $baseline = $this->write('{"hello_world": {"ops_per_sec": 1}}');
        chmod($baseline, 0o000);
        $readable = is_readable($baseline);

        [$status, $stdout, $stderr] = $this->runGate('--baseline=' . $baseline, '--threshold=5');
        chmod($baseline, 0o600);

        self::assertSame($readable ? 0 : 1, $status, $stdout . $stderr);
        self::assertSame(!$readable, str_contains($stderr, 'Could not read the baseline'), $stderr);
    }

    /**
     * The planted file IS the file that used to be committed.
     *
     * tools/php/benchmark-baseline.json contained one `_comment` key and nothing
     * else for the whole release-candidate phase. The script skips
     * underscore-prefixed keys as metadata, so the baseline decoded to an empty
     * map, every benchmark printed NEW/OK, and the gate exited 0 — under a check
     * named "Performance Regression Check", on every pull request, while README.md
     * told readers the numbers were compared against a stored baseline.
     *
     * The second case here is the one that keeps this closed after the placeholder
     * is gone: a baseline full of real measurements under names no benchmark
     * answers to any more produces the identical all-NEW table, and that is what a
     * rename does on the day it lands.
     */
    #[Test]
    public function itRefusesABaselineThatMatchesNothingRatherThanCallingItAllNew(): void
    {
        $placeholder = $this->write('{"_comment": "Auto-generated benchmark baseline."}');

        [$status, $stdout, $stderr] = $this->runGate('--baseline=' . $placeholder, '--threshold=5');

        self::assertSame(
            1,
            $status,
            'RunBenchmarks.php reported success against a baseline holding no measurement at all. '
            . 'That is not a hypothetical: it is the file this repository shipped, and it is why a '
            . 'green performance check meant nothing for an entire release-candidate phase.',
        );
        self::assertStringContainsString('Nothing was compared', $stderr);
        self::assertStringContainsString('NEW', $stdout);

        $renamed = $this->write('{"hello_wrold": {"ops_per_sec": 1000000}}');

        [$status, , $stderr] = $this->runGate('--baseline=' . $renamed, '--threshold=5');

        self::assertSame(
            1,
            $status,
            'a baseline naming only benchmarks that no longer exist was accepted. A rename produces '
            . 'exactly this shape, so the gate would go quiet on the day of the rename and stay '
            . 'quiet until somebody noticed the table was all NEW.',
        );
        self::assertStringContainsString('Nothing was compared', $stderr);
    }

    /**
     * A baseline that is not there has verified nothing.
     *
     * This branch used to print the current numbers and exit 0, which meant a
     * workflow whose recording step wrote the baseline somewhere else — a renamed
     * temp directory, a typo in a path — got a green check from a comparison that
     * never happened. benchmark-regression.yml now passes the same path to two
     * steps, so that typo is one character away.
     */
    #[Test]
    public function itRefusesABaselinePathThatDoesNotExist(): void
    {
        $absent = sys_get_temp_dir() . '/pulsar-baseline-absent-' . bin2hex(random_bytes(6)) . '.json';

        [$status, , $stderr] = $this->runGate('--baseline=' . $absent, '--threshold=5');

        self::assertSame(
            1,
            $status,
            'a missing baseline was reported as success. "Nothing to compare against" and "within '
            . 'threshold" are not the same answer, and only one of them belongs on a green check.',
        );
        self::assertStringContainsString('No baseline found', $stderr);
    }

    /**
     * The control: measured against a baseline it beats, the gate passes.
     *
     * Scaling down by ten makes every current figure an improvement. Without this
     * case, a script that exited 1 unconditionally — the audited shape of
     * check_compliance_claims.php — would satisfy both refusals above.
     */
    #[Test]
    public function itPassesWhenNothingRegressed(): void
    {
        $baseline = $this->baselineScaledBy(0.1);

        [$status, $stdout] = $this->runGate('--baseline=' . $baseline, '--threshold=5');

        self::assertSame(0, $status, $stdout);
        self::assertStringContainsString('Improvements:', $stdout);
        self::assertStringContainsString('within threshold', $stdout);
    }

    /**
     * No run is a million percent off its own baseline: each change is within, and none is an improvement.
     */
    #[Test]
    public function aChangeWithinTheThresholdIsNeitherARegressionNorAnImprovement(): void
    {
        $baseline = $this->baselineScaledBy(1.0);

        [$status, $stdout] = $this->runGate('--baseline=' . $baseline, '--threshold=1000000');

        self::assertSame(0, $status, $stdout);
        self::assertStringNotContainsString('FAST', $stdout);
        self::assertStringNotContainsString('Improvements:', $stdout);
        self::assertStringContainsString('within threshold', $stdout);
    }

    /**
     * Nothing can be divided by a figure of zero: its row says SKIP, and the other benchmarks are judged.
     */
    #[Test]
    public function aRecordedFigureOfZeroIsSkippedRatherThanDividedBy(): void
    {
        $figures = json_decode((string) file_get_contents($this->baselineScaledBy(0.1)), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($figures);
        self::assertArrayHasKey('hello_world', $figures);
        $figures['hello_world'] = ['ops_per_sec' => 0];

        [$status, $stdout, $stderr] = $this->runGate(
            '--baseline=' . $this->write(json_encode($figures, JSON_THROW_ON_ERROR)),
            '--threshold=5',
        );

        self::assertSame(0, $status, $stdout . $stderr);
        self::assertMatchesRegularExpression('/^hello_world .* SKIP$/m', $stdout);
        self::assertStringContainsString('Improvements:', $stdout);
    }

    /**
     * A first recording may name a directory that is not there yet.
     */
    #[Test]
    public function itCreatesTheDirectoryItRecordsInto(): void
    {
        $directory = sys_get_temp_dir() . '/pulsar-baseline-' . bin2hex(random_bytes(6));
        $recorded = $directory . '/baseline.json';
        $this->written = [$recorded, $directory];

        [$status, $stdout, $stderr] = $this->runGate('--baseline=' . $recorded, '--update-baseline');

        self::assertSame(0, $status, $stdout . $stderr);
        self::assertFileExists($recorded, 'the baseline was reported as updated and written nowhere');
    }

    /**
     * A benchmark the code under comparison cannot run measured nothing: refused.
     */
    #[Test]
    public function itRefusesAComparisonInWhichABenchmarkCannotRun(): void
    {
        $baseline = $this->baselineScaledBy(0.1);

        [$status, , $stderr] = $this->runGate('--autoload=' . $this->autoloadWithoutRouteCompiler(), '--baseline=' . $baseline, '--threshold=5');

        self::assertSame(
            1,
            $status,
            'a comparison passed while a benchmark could not run, so a pull request that breaks a '
            . 'benchmarked path would pass the regression check by measuring nothing on it.',
        );
        self::assertStringContainsString('route_compilation cannot run', $stderr);
    }

    /**
     * Recording against a base that predates a benchmark leaves it out, reported, so it
     * reads as new rather than failing the run.
     */
    #[Test]
    public function itRecordsWhatTheBaseCanRunAndNamesWhatItCannot(): void
    {
        $recorded = $this->write('');

        [$status, $stdout, $stderr] = $this->runGate(
            '--autoload=' . $this->autoloadWithoutRouteCompiler(),
            '--baseline=' . $recorded,
            '--update-baseline',
        );

        self::assertSame(0, $status, $stdout . $stderr);
        self::assertStringContainsString('route_compilation cannot run', $stderr);

        /** @var mixed $decoded */
        $decoded = json_decode((string) file_get_contents($recorded), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertArrayHasKey('hello_world', $decoded);
        self::assertArrayNotHasKey('route_compilation', $decoded, 'a benchmark that could not run was recorded');
    }

    /**
     * An autoloader for this repository in which RouteCompiler cannot compile.
     */
    private function autoloadWithoutRouteCompiler(): string
    {
        $path = sys_get_temp_dir() . '/pulsar-autoload-' . bin2hex(random_bytes(6)) . '.php';
        $this->written[] = $path;
        file_put_contents($path, "<?php\n\nnamespace Pulsar\\Routing;\n\n"
            . "final class RouteCompiler\n{\n    public function compile(array \$routes): never\n    {\n"
            . "        throw new \\LogicException('planted: absent from this side');\n    }\n}\n\n"
            . 'require ' . var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true) . ";\n");

        return $path;
    }

    /**
     * Record a real baseline, then scale every figure by the given factor.
     *
     * @return string path to the scaled baseline
     */
    private function baselineScaledBy(float $factor): string
    {
        $recorded = sys_get_temp_dir() . '/pulsar-baseline-' . bin2hex(random_bytes(6)) . '.json';
        $this->written[] = $recorded;

        [$status, $stdout, $stderr] = $this->runGate('--baseline=' . $recorded, '--update-baseline');

        self::assertSame(0, $status, 'could not record a baseline: ' . $stdout . $stderr);

        /** @var mixed $decoded */
        $decoded = json_decode((string) file_get_contents($recorded), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertNotSame([], $decoded, 'the recorded baseline is empty, so nothing would be compared');

        $scaled = [];

        /** @var mixed $entry */
        foreach ($decoded as $name => $entry) {
            self::assertIsArray($entry);
            self::assertArrayHasKey('ops_per_sec', $entry);
            self::assertIsNumeric($entry['ops_per_sec']);

            $scaled[$name] = ['ops_per_sec' => (float) $entry['ops_per_sec'] * $factor];
        }

        $path = sys_get_temp_dir() . '/pulsar-baseline-scaled-' . bin2hex(random_bytes(6)) . '.json';
        $this->written[] = $path;
        file_put_contents($path, json_encode($scaled, JSON_THROW_ON_ERROR));

        return $path;
    }

    /**
     * Write a baseline document verbatim and register it for removal.
     */
    private function write(string $contents): string
    {
        $path = sys_get_temp_dir() . '/pulsar-baseline-' . bin2hex(random_bytes(6)) . '.json';
        $this->written[] = $path;
        file_put_contents($path, $contents);

        return $path;
    }

    /**
     * @return array{0: int, 1: string, 2: string} exit code, stdout, stderr
     */
    private function runGate(string ...$arguments): array
    {
        return $this->runScript(self::SCRIPT, '--iterations=20', '--warmup=2', ...$arguments);
    }
}
