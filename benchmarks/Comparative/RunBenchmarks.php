<?php

declare(strict_types=1);

/**
 * Compares the comparative suite with a baseline recorded from the merge base on the same runner.
 * Usage: RunBenchmarks.php [--autoload=PATH] [--baseline=PATH] [--update-baseline | --report]
 *     [--threshold=5] [--iterations=N] [--warmup=N]. Comparing nothing is refused.
 */

use Pulsar\Benchmark\Comparative\ComparativeSuite;

/**
 * Read a `--name=value` option, falling back when it is absent or repeated.
 *
 * getopt() returns `false` for a flag given without a value and a `list` when
 * the same option is passed more than once, so the raw value is not a string.
 *
 * @param array<string, list<string>|string|false> $options
 */
function comparative_option(array $options, string $name, string $default): string
{
    $value = $options[$name] ?? null;

    return is_string($value) ? $value : $default;
}

/**
 * Decode a benchmark result map, rejecting anything that is not one.
 *
 * @return array<string, float> Benchmark name => operations per second
 */
function comparative_decode_results(string $json, string $source): array
{
    /** @var mixed $decoded */
    $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

    if (!is_array($decoded)) {
        throw new RuntimeException("{$source} did not decode to a benchmark map.");
    }

    $results = [];

    /** @var mixed $entry */
    foreach ($decoded as $name => $entry) {
        if (!is_string($name)) {
            throw new RuntimeException("{$source} has a non-string benchmark name.");
        }

        // Underscore-prefixed keys are metadata; the count of compared benchmarks
        // after the loop is what refuses a baseline holding nothing else.
        if (str_starts_with($name, '_')) {
            continue;
        }

        if (!is_array($entry) || !isset($entry['ops_per_sec']) || !is_numeric($entry['ops_per_sec'])) {
            throw new RuntimeException("{$source} entry \"{$name}\" has no numeric ops_per_sec.");
        }

        $results[$name] = (float) $entry['ops_per_sec'];
    }

    return $results;
}

/**
 * Re-emit the validated map in the on-disk baseline shape, `{"name": {"ops_per_sec": N}}`. Validation
 * flattens each entry to its figure, and the reader above rejects a flat map.
 *
 * @param array<string, float> $results
 * @return array<string, array{ops_per_sec: float}>
 */
function comparative_baseline_document(array $results): array
{
    $document = [];

    foreach ($results as $name => $opsPerSecond) {
        $document[$name] = ['ops_per_sec' => $opsPerSecond];
    }

    return $document;
}

/**
 * Record this run as the baseline, creating its directory when there is none.
 *
 * @param array<string, float> $results
 */
function comparative_write_baseline(string $path, array $results): void
{
    $dir = dirname($path);

    if (!is_dir($dir)) {
        mkdir($dir, 0o755, true);
    }

    file_put_contents($path, json_encode(comparative_baseline_document($results), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    fprintf(STDOUT, "Baseline updated at %s\n", $path);
}

/**
 * The recorded baseline. One that is not there has verified nothing: exit 1, never 0.
 *
 * @param array<string, float> $currentResults printed when there is no baseline to compare them with
 * @return array<string, float>
 */
function comparative_read_baseline(string $path, array $currentResults): array
{
    if (!is_file($path)) {
        fwrite(STDERR, "No baseline found at {$path}. Run with --update-baseline first.\n");
        echo json_encode(comparative_baseline_document($currentResults), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";

        exit(1);
    }

    $baselineJson = file_get_contents($path);

    if ($baselineJson === false) {
        fwrite(STDERR, "Could not read the baseline at {$path}.\n");

        exit(1);
    }

    return comparative_decode_results($baselineJson, "Baseline {$path}");
}

/**
 * Print the comparison, and return what moved past the threshold and how many were compared: counted, not
 * inferred from the baseline's size, since one full of names no benchmark answers to compares nothing.
 *
 * @param array<string, float> $currentResults
 * @param array<string, float> $baseline
 * @return array{
 *     compared: int,
 *     regressions: list<array{name: string, change: float, baseline: float, current: float}>,
 *     improvements: list<array{name: string, change: float}>
 * }
 */
function comparative_compare(array $currentResults, array $baseline, float $threshold): array
{
    $compared = 0;
    $regressions = [];
    $improvements = [];

    echo "\nPerformance Comparison vs Baseline\n";
    echo str_repeat('=', 70) . "\n";
    echo sprintf("%-30s %12s %12s %8s %6s\n", 'Benchmark', 'Baseline', 'Current', 'Change', 'Status');
    echo str_repeat('-', 70) . "\n";

    foreach ($currentResults as $name => $currentOps) {
        if (!isset($baseline[$name])) {
            echo sprintf("%-30s %12s %12s %8s %6s\n", $name, 'N/A', number_format($currentOps), 'NEW', 'OK');

            continue;
        }

        ++$compared;
        $baseOps = $baseline[$name];

        // A zero baseline is not a 0%-change measurement, it is an unusable one:
        // dividing by it raises DivisionByZeroError and would abort the whole gate.
        if ($baseOps <= 0.0) {
            echo sprintf("%-30s %12s %12s %8s %6s\n", $name, number_format($baseOps), number_format($currentOps), 'N/A', 'SKIP');

            continue;
        }

        $changePercent = (($currentOps - $baseOps) / $baseOps) * 100;
        $changeStr = sprintf('%+.1f%%', $changePercent);

        $status = 'OK';

        if ($changePercent < -$threshold) {
            $status = 'FAIL';
            $regressions[] = ['name' => $name, 'change' => $changePercent, 'baseline' => $baseOps, 'current' => $currentOps];
        } elseif ($changePercent > $threshold) {
            $status = 'FAST';
            $improvements[] = ['name' => $name, 'change' => $changePercent];
        }

        echo sprintf(
            "%-30s %12s %12s %8s %6s\n",
            $name,
            number_format($baseOps),
            number_format($currentOps),
            $changeStr,
            $status,
        );
    }

    echo str_repeat('=', 70) . "\n";

    return ['compared' => $compared, 'regressions' => $regressions, 'improvements' => $improvements];
}

/**
 * A comparison in which nothing was compared did not pass; a renamed benchmark produces exactly this shape,
 * so the count is asserted rather than inferred.
 */
function comparative_require_match(int $compared, string $baselinePath, int $recorded, int $measured): void
{
    if ($compared !== 0) {
        return;
    }

    fwrite(STDERR, sprintf(
        "Nothing was compared.\n\n"
        . 'The baseline at %s named %d benchmark(s), none of which matched the %d measured on this '
        . "run, so every row above says NEW and the exit code would have said OK.\n\n"
        . 'Either the baseline holds no measurements -- record one with --update-baseline -- or a '
        . 'benchmark has been renamed while the baseline still names the old one, in which case '
        . "re-record it in the change that renames the benchmark.\n",
        $baselinePath,
        $recorded,
        $measured,
    ));

    exit(1);
}

/**
 * @param list<array{name: string, change: float, baseline: float, current: float}> $regressions
 */
function comparative_print_regressions(array $regressions, float $threshold): void
{
    echo "\nREGRESSIONS DETECTED (>{$threshold}% slower):\n";

    foreach ($regressions as $r) {
        echo sprintf(
            "  %s: %.1f%% slower (was %s ops/s, now %s ops/s)\n",
            $r['name'],
            abs($r['change']),
            number_format($r['baseline']),
            number_format($r['current']),
        );
    }
}

/**
 * @param list<array{name: string, change: float}> $improvements
 */
function comparative_print_improvements(array $improvements): void
{
    if ($improvements === []) {
        return;
    }

    echo "\nImprovements:\n";

    foreach ($improvements as $imp) {
        echo sprintf("  %s: %.1f%% faster\n", $imp['name'], $imp['change']);
    }
}

$options = getopt('', ['autoload:', 'baseline:', 'update-baseline', 'report', 'threshold:', 'iterations:', 'warmup:']);

if ($options === false) {
    fwrite(STDERR, "Could not parse command-line options.\n");

    exit(1);
}

$autoload = comparative_option($options, 'autoload', __DIR__ . '/../../vendor/autoload.php');

if (!is_file($autoload)) {
    fwrite(STDERR, "No autoloader at {$autoload}.\n");

    exit(1);
}

require_once $autoload;
require_once __DIR__ . '/ComparativeSuite.php';

$baselinePath = comparative_option($options, 'baseline', __DIR__ . '/../../tools/php/benchmark-baseline.json');
$updateBaseline = isset($options['update-baseline']);
$threshold = (float) comparative_option($options, 'threshold', '5.0');

// The sample size is an option so a test can exercise the gate in seconds; CI
// passes neither and gets these defaults.
$measured = new ComparativeSuite(
    iterations: max(1, (int) comparative_option($options, 'iterations', '5000')),
    warmup: max(0, (int) comparative_option($options, 'warmup', '200')),
)->measure();

foreach ($measured['unavailable'] as $name => $reason) {
    fwrite(STDERR, "Benchmark {$name} cannot run against this code: {$reason}\n");
}

if (isset($options['report'])) {
    echo json_encode($measured, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";

    exit($measured['unavailable'] === [] ? 0 : 1);
}

$currentResults = array_map(static fn(array $result): float => $result['ops_per_sec'], $measured['results']);

if ($updateBaseline) {
    comparative_write_baseline($baselinePath, $currentResults);

    exit(0);
}

if ($measured['unavailable'] !== []) {
    fwrite(STDERR, "A benchmark that cannot run has measured nothing; the comparison is refused.\n");

    exit(1);
}

$baseline = comparative_read_baseline($baselinePath, $currentResults);
[
    'compared' => $compared,
    'regressions' => $regressions,
    'improvements' => $improvements,
] = comparative_compare($currentResults, $baseline, $threshold);

comparative_require_match($compared, $baselinePath, count($baseline), count($currentResults));

if ($regressions !== []) {
    comparative_print_regressions($regressions, $threshold);

    exit(1);
}

comparative_print_improvements($improvements);

echo "\nAll benchmarks within threshold. OK.\n";

exit(0);
