<?php

declare(strict_types=1);

namespace Pulsar\Tests\Unit\Tooling;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Pulsar\Core\Kernel;
use Pulsar\Http\Message\Response;
use Pulsar\Http\Message\ServerRequest;
use Pulsar\Tests\Benchmark\Support\BootBenchmarkKernel;
use Pulsar\Tests\Support\Gates\GuardsGate;
use Pulsar\Tests\Unit\Tooling\Fixture\PerformanceBudget\Erroring\ErroringBench;
use Pulsar\Tests\Unit\Tooling\Support\InvokesCiScript;
use RuntimeException;

use function array_filter;
use function array_values;
use function assert;
use function bin2hex;
use function explode;
use function file_get_contents;
use function file_put_contents;
use function is_array;
use function is_file;
use function json_decode;
use function json_encode;
use function preg_match;
use function preg_replace;
use function random_bytes;
use function realpath;
use function str_starts_with;
use function sys_get_temp_dir;
use function unlink;

use const JSON_THROW_ON_ERROR;

/**
 * Guards the Tier A performance gate: the budgets, and the machinery under them.
 *
 * The audited defect was not a slow benchmark. It was a benchmark that measured
 * nothing — `benchKernelBootAndHandle()` asserted under 500 microseconds while
 * executing ZERO of the 51 wirings, inside a job called "Tier A: Performance
 * Budgets (Hard Gate)". Three separate things had to be true for that gate to
 * mean anything again, and none of the three had a test:
 *
 *   1. phpbench must actually FAIL when a subject misses its #[Assert] budget.
 *      77 budgets are declared across tests/Benchmark; if the assertion machinery
 *      is misconfigured, all 77 are decoration.
 *   2. The kernel under measurement must really be a booted one — the repair for
 *      the audited defect, which is one constructor argument away from returning.
 *   3. The workflow step must let phpbench's non-zero exit reach the job. It pipes
 *      into `tee`, and without pipefail the step's status is tee's, which is
 *      always 0.
 *
 * Each of the three is planted and observed refusing below. The fixtures for (1)
 * live under Fixture/PerformanceBudget/ rather than in tests/Benchmark, so that a
 * deliberately unmeetable budget can exist in this repository without turning the
 * real Tier A job red.
 */
#[CoversNothing]
#[GuardsGate(gate: 'composer bench:ci', plants: 'a subject missing its declared #[Assert] budget, a kernel benchmark that ran no wirings, and a Tier A job whose pipefail shell has been removed so tee swallows phpbench exit 2')]
final class PerformanceBudgetGateTest extends TestCase
{
    use InvokesCiScript;

    private const string PHPBENCH = __DIR__ . '/../../../vendor/bin/phpbench';
    private const string CONFIG = __DIR__ . '/../../../tools/php/phpbench.json';
    private const string WORKFLOW = __DIR__ . '/../../../.github/workflows/ci.yml';
    private const string COMPOSER = __DIR__ . '/../../../composer.json';

    /** @var list<string> */
    private array $written = [];

    protected function tearDown(): void
    {
        foreach ($this->written as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }

        $this->written = [];
    }

    /**
     * The planted regression: a subject three orders of magnitude over its budget.
     */
    #[Test]
    public function itFailsWhenASubjectMissesItsDeclaredBudget(): void
    {
        [$status, $stdout, $stderr] = $this->runBenchmarks('Breached');

        self::assertNotSame(
            0,
            $status,
            'phpbench reported success on a subject 2000x over its declared budget. What ships on '
            . 'that silence: all 77 #[Assert] budgets across tests/Benchmark become decoration, and '
            . '"Tier A: Performance Budgets (Hard Gate)" goes green on any regression at all — the '
            . 'audited defect restored, with the numbers still printed in the job summary as though '
            . 'they had been checked.' . $stdout . $stderr,
        );

        // The code, not just its sign: CI distinguishes a breached budget (2) from
        // a runner that could not start (1), and a step checking only for 1 would
        // walk past every failed assertion.
        self::assertSame(2, $status, $stdout . $stderr);
    }

    /**
     * A subject that errors fails the gate, and the log says why.
     */
    #[Test]
    public function itReportsWhyASubjectErrored(): void
    {
        [$status, $stdout, $stderr] = $this->runBenchmarks('Erroring');

        self::assertNotSame(0, $status, $stdout . $stderr);
        self::assertStringContainsString(
            ErroringBench::MESSAGE,
            $stdout . $stderr,
            'phpbench failed on an erroring subject without printing the error, so the CI log of '
            . 'a red Tier A job gives no reason for it.',
        );
    }

    /**
     * Budgets are timed on a monotonic clock, so a wall-clock step cannot skew one.
     *
     * The fixture inspects the script that calls it; the stock executor, planted
     * back, must be refused by the same fixture.
     */
    #[Test]
    public function itTimesSubjectsOnAMonotonicClock(): void
    {
        [$status, $stdout, $stderr] = $this->runBenchmarks('Monotonic');

        self::assertSame(0, $status, 'the configured executor does not time with hrtime(): ' . $stdout . $stderr);

        [$planted, $plantedOut, $plantedErr] = $this->runBenchmarks('Monotonic', ['runner.executor' => 'remote']);

        self::assertNotSame(
            0,
            $planted,
            'the fixture accepted the wall-clock executor, so it cannot tell the two apart: ' . $plantedOut . $plantedErr,
        );
    }

    /**
     * The control: the same runner, a budget that is met, exit 0.
     */
    #[Test]
    public function itPassesWhenTheSubjectIsWithinItsBudget(): void
    {
        [$status, $stdout, $stderr] = $this->runBenchmarks('Within');

        self::assertSame(0, $status, $stdout . $stderr);
    }

    /**
     * The audited defect itself, planted: a kernel that ran no wirings.
     *
     * `new Kernel()` is the exact shape both boot subjects used while the gate was
     * asleep. `Kernel::boot()` gates the whole wiring loop behind a non-null
     * ConfigManager, so this kernel constructs a container, matches one route and
     * returns — measuring about 200 microseconds of object construction under a
     * budget written for a framework boot.
     */
    #[Test]
    public function itRefusesToBenchmarkAKernelThatRanNoWirings(): void
    {
        $request = new ServerRequest(method: 'GET', uri: BootBenchmarkKernel::ROUTE);

        $unwired = new Kernel();
        $unwired->router()->get(BootBenchmarkKernel::ROUTE, static fn(): Response => Response::text('ok'));
        $unwired->handle($request);

        $factory = new BootBenchmarkKernel();
        $refusal = null;

        // The refusal is caught rather than declared with expectException, and
        // nothing is asserted inside the try: PHPUnit's own AssertionFailedError
        // descends from RuntimeException, so a self::fail() in there would be
        // caught by the same handler and inspected as though it were the subject's
        // answer.
        try {
            $factory->assertWiringsRan($unwired);
        } catch (RuntimeException $thrown) {
            $refusal = $thrown;
        }

        self::assertNotNull(
            $refusal,
            'BootBenchmarkKernel::assertWiringsRan() accepted a kernel built without a '
            . 'ConfigManager. What ships on that silence: the audited defect exactly — boot '
            . 'benchmarks measuring object construction instead of a boot, passing their budgets '
            . 'with headroom while being structurally incapable of seeing a boot regression, '
            . 'because a benchmark that stops exercising its subject gets FASTER and so its '
            . 'budget passes harder the more broken it is.',
        );
        self::assertStringContainsString('not measuring a boot', $refusal->getMessage());
        self::assertStringContainsString('ConfigWiring', $refusal->getMessage());
    }

    /**
     * The fixture path the benchmarks hand the kernel must be one the kernel can export.
     *
     * `Kernel::boot()` takes ownership of PULSAR_BASE_PATH whenever nothing else has
     * set it, exporting the parent of the config directory it was given — into the
     * PROCESS, for everything that runs afterwards. So the spelling of this path is
     * not private to the benchmark: written as `__DIR__ . '/../Fixtures/BootProject/config'`
     * it exported a project root with a `..` segment still in it, and
     * `MaintenanceMode` and `WritablePathGuard` both refuse a storage path containing
     * one. Nine tests of `BundledExtensionContractTest` — a different suite, nothing
     * to do with benchmarks, green in isolation — died on it, reporting a path that
     * appears in no source file.
     *
     * `RestoresBasePathAnchorExtension` now stops the anchor going missing in the
     * first place, and `Kernel::anchorBasePath()` resolves what it exports. This is
     * the third lock: the value handed in is already the resolved one, so none of the
     * above is being relied on to hold.
     */
    #[Test]
    public function theBenchmarkFixturePathIsResolvedBeforeAnyKernelCanExportIt(): void
    {
        $configPath = BootBenchmarkKernel::configPath();

        self::assertDirectoryExists(
            $configPath,
            'the boot benchmark fixture project is gone, so the benchmarks measure a kernel '
            . 'with no configuration to load',
        );
        self::assertStringNotContainsString(
            '..',
            $configPath,
            'the boot benchmark hands the kernel a config path spelled with a parent segment. '
            . 'boot() exports the parent of that path as PULSAR_BASE_PATH for the whole process, '
            . 'so the traversal outlives the benchmark and every later path helper carries it.',
        );
        self::assertSame(
            realpath($configPath),
            $configPath,
            'the fixture config path is not its own resolved form',
        );
    }

    /**
     * The control: the kernel the benchmarks really build passes the same check.
     *
     * Without it, the refusal above is equally explained by a check that refuses
     * every kernel — which would fail the Tier A job for everyone and get deleted
     * within a day.
     */
    #[Test]
    public function itAcceptsTheKernelTheBenchmarksActuallyMeasure(): void
    {
        $factory = new BootBenchmarkKernel();
        $request = new ServerRequest(method: 'GET', uri: BootBenchmarkKernel::ROUTE);

        $kernel = $factory->bootAndHandle($request);
        $factory->assertWiringsRan($kernel);

        // Not a formality: the profile is the kernel's own record that a boot
        // happened, and it is what the fourth clause of assertWiringsRan() reads
        // to tell a cold boot from a cached one.
        self::assertNotNull(
            $kernel->bootProfile(),
            'the benchmarked kernel reports no boot profile, so nothing here observed a boot',
        );
    }

    /**
     * The third leg: phpbench's exit code has to survive the pipe into `tee`.
     *
     * GitHub's implicit shell is `bash -e {0}` WITHOUT pipefail, so a step written
     * as `composer bench:ci | tee file` exits with tee's status — always 0 — and
     * the hard gate cannot fail whatever phpbench decides. The repair is one line:
     * `shell: bash` on the job, which is `bash --noprofile --norc -eo pipefail`.
     *
     * The check is applied twice: to the workflow as committed, and to the same
     * text with that one line taken out. A checker that could not tell the two
     * apart would be reporting the repair rather than verifying it.
     */
    #[Test]
    public function itKeepsPipefailOverTheBenchmarkPipeline(): void
    {
        $workflow = (string) file_get_contents(self::WORKFLOW);
        $job = $this->tierAJob($workflow);

        self::assertStringContainsString(
            '| tee',
            $job,
            'the Tier A job no longer pipes its benchmark output; re-derive this check against '
            . 'whatever it does now, because the pipefail requirement below was written for a pipe.',
        );

        self::assertTrue(
            $this->declaresPipefailShell($job),
            'The Tier A job pipes phpbench through tee without declaring `shell: bash`. What ships '
            . 'on that silence: the implicit `bash -e {0}` hands the step tee\'s exit status instead '
            . 'of phpbench\'s, so a breached budget prints in the log, lands in the job summary, and '
            . 'passes — a job named "Hard Gate" that cannot fail on a performance budget.',
        );

        $reverted = (string) preg_replace('/\n *shell: bash\n/', "\n", $job, 1);

        self::assertNotSame($job, $reverted, 'the repair was not found, so removing it proved nothing');
        self::assertFalse(
            $this->declaresPipefailShell($reverted),
            'the check passes on a job with the pipefail shell removed, so it is not checking for it',
        );
    }

    /**
     * Extract the Tier A job block from the workflow.
     */
    private function tierAJob(string $workflow): string
    {
        $matched = preg_match('/\n  php-benchmark-tier-a:\n(?:.*\n)*?(?=\n  [a-z0-9-]+:\n)/', $workflow, $matches);

        self::assertSame(
            1,
            $matched,
            'the php-benchmark-tier-a job is not in ci.yml under that name; this gate test must be '
            . 'pointed at whatever replaced it rather than quietly measuring nothing.',
        );

        return $matches[0];
    }

    /**
     * Whether the job block asks for the shell that carries a pipeline's failure.
     *
     * Comments are stripped first. The word "pipefail" appears in this job's own
     * explanation of why the line is there, and a check satisfied by a comment
     * about a control is the shape this whole exercise exists to remove.
     */
    private function declaresPipefailShell(string $job): bool
    {
        $withoutComments = (string) preg_replace('/^\s*#.*$/m', '', $job);

        return preg_match('/^\s*shell:\s*bash\s*$/m', $withoutComments) === 1;
    }

    /**
     * Run one fixture directory of benchmarks under the repository's own phpbench
     * configuration, and return what the runner said.
     *
     * The real config is reused rather than reinvented so that the pinned child
     * interpreter (`runner.php_config`: OPcache on, JIT off, Xdebug off) applies
     * here too — the settings that make a budget mean the same thing on every
     * machine. Only the two paths are redirected at the fixture.
     *
     * @param array<string, string> $overrides configuration keys replaced for a planted run
     *
     * @return array{0: int, 1: string, 2: string} exit code, stdout, stderr
     */
    private function runBenchmarks(string $fixture, array $overrides = []): array
    {
        /** @var mixed $decoded */
        $decoded = json_decode((string) file_get_contents(self::CONFIG), true, 512, JSON_THROW_ON_ERROR);
        assert(is_array($decoded));

        $bootstrap = realpath(__DIR__ . '/../../../tools/php/bootstrap.php');
        $path = realpath(__DIR__ . '/Fixture/PerformanceBudget/' . $fixture);

        self::assertIsString($bootstrap);
        self::assertIsString($path, 'the ' . $fixture . ' benchmark fixture is missing');

        $decoded['runner.bootstrap'] = $bootstrap;
        $decoded['runner.path'] = $path;
        $decoded = [...$decoded, ...$overrides];

        $configPath = sys_get_temp_dir() . '/pulsar-phpbench-' . bin2hex(random_bytes(6)) . '.json';
        $this->written[] = $configPath;
        file_put_contents($configPath, json_encode($decoded, JSON_THROW_ON_ERROR));

        // The flags read from `composer bench:ci` itself, so what is under test is
        // the gate CI runs rather than a friendlier invocation of the same tool.
        return $this->runScript(self::PHPBENCH, 'run', '--config=' . $configPath, ...$this->benchCiFlags());
    }

    /**
     * The options of the `bench:ci` composer script, its --config excepted.
     *
     * @return list<string>
     */
    private function benchCiFlags(): array
    {
        /** @var mixed $composer */
        $composer = json_decode((string) file_get_contents(self::COMPOSER), true, 512, JSON_THROW_ON_ERROR);
        $script = is_array($composer) && is_array($composer['scripts'] ?? null) ? $composer['scripts']['bench:ci'] ?? null : null;

        self::assertIsString($script, 'composer.json no longer defines bench:ci as a single command');

        $flags = array_values(array_filter(
            explode(' ', $script),
            static fn(string $token): bool => str_starts_with($token, '--') && !str_starts_with($token, '--config='),
        ));

        self::assertNotSame([], $flags, 'bench:ci passes no options, so this test would run a different command');

        return $flags;
    }
}
