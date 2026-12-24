<?php

declare(strict_types=1);

namespace Pulsar\Tests\Benchmark\Support;

use RuntimeException;

use function fclose;
use function file_exists;
use function file_get_contents;
use function is_array;
use function is_resource;
use function is_string;
use function json_decode;
use function preg_match;
use function proc_close;
use function proc_open;
use function sprintf;
use function stream_get_contents;
use function trim;

use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

/**
 * Runs each memory scenario in a fresh PHP process, under the interpreter settings phpbench pins for
 * its own children (`runner.php_config`), so a budget means the same thing on every machine.
 */
final class MemoryProfileRunner
{
    private const string PHPBENCH_CONFIG = __DIR__ . '/../../../tools/php/phpbench.json';

    private readonly string $phpBinary;
    private readonly string $scenarioDir;

    public function __construct(
        ?string $phpBinary = null,
        ?string $scenarioDir = null,
    ) {
        $this->phpBinary = $phpBinary ?? PHP_BINARY;
        $this->scenarioDir = $scenarioDir ?? __DIR__ . '/../Scenarios';
    }

    /**
     * The ini settings every scenario process runs under.
     *
     * @return array<string, string>
     */
    public static function pinnedIni(): array
    {
        $json = file_get_contents(self::PHPBENCH_CONFIG);
        $config = json_decode($json === false ? '' : $json, true, 8, JSON_THROW_ON_ERROR);
        $ini = is_array($config) ? $config['runner.php_config'] ?? null : null;

        if (!is_array($ini) || $ini === []) {
            throw new RuntimeException('tools/php/phpbench.json declares no runner.php_config to pin scenarios to.');
        }

        $pinned = [];

        foreach ($ini as $key => $value) {
            if (!is_string($key) || !is_string($value)) {
                throw new RuntimeException('runner.php_config must map ini names to string values.');
            }

            $pinned[$key] = $value;
        }

        return $pinned;
    }

    /**
     * Run a memory profiling scenario and return the peak memory in bytes.
     *
     * @return array{peak_bytes: int, stdout: string}
     */
    public function run(string $scenarioName): array
    {
        $scriptPath = sprintf('%s/%s.php', $this->scenarioDir, $scenarioName);

        if (!file_exists($scriptPath)) {
            throw new RuntimeException(sprintf(
                'Memory scenario script not found: %s',
                $scriptPath,
            ));
        }

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open(
            $this->command($scriptPath),
            $descriptors,
            $pipes,
        );

        if (!is_resource($process)) {
            throw new RuntimeException(sprintf(
                'Failed to spawn memory profiling process for scenario: %s',
                $scenarioName,
            ));
        }

        fclose($pipes[0]);

        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);

        fclose($pipes[1]);
        fclose($pipes[2]);

        $exitCode = proc_close($process);

        if ($exitCode !== 0) {
            throw new RuntimeException(sprintf(
                "Memory scenario '%s' failed (exit %d): %s",
                $scenarioName,
                $exitCode,
                $stderr ?: '(no stderr)',
            ));
        }

        $reported = trim($stdout ?: '');

        // A cast reads any non-number as 0 bytes, under every budget: a missing
        // measurement must fail, never pass.
        if (preg_match('/^\d+$/', $reported) !== 1) {
            throw new RuntimeException(sprintf(
                "Memory scenario '%s' reported no peak measurement; it printed %s. A budget cannot "
                . 'be enforced against that, and reading it as zero bytes would pass every budget.',
                $scenarioName,
                $reported === '' ? '(nothing)' : '"' . $reported . '"',
            ));
        }

        $peakBytes = (int) $reported;

        return [
            'peak_bytes' => $peakBytes,
            'stdout' => $stdout ?: '',
        ];
    }

    /**
     * @return list<string>
     */
    private function command(string $scriptPath): array
    {
        $command = [$this->phpBinary];

        foreach (self::pinnedIni() as $key => $value) {
            $command[] = '-d';
            $command[] = $key . '=' . $value;
        }

        $command[] = $scriptPath;

        return $command;
    }

    /**
     * Assert that a scenario's peak memory is within budget.
     *
     * @param int $maxBytes Maximum allowed peak memory in bytes
     */
    public function assertWithinBudget(string $scenarioName, int $maxBytes): void
    {
        $result = $this->run($scenarioName);

        if ($result['peak_bytes'] > $maxBytes) {
            throw new RuntimeException(sprintf(
                "Memory budget exceeded for '%s': %d bytes (budget: %d bytes, over by %d bytes)",
                $scenarioName,
                $result['peak_bytes'],
                $maxBytes,
                $result['peak_bytes'] - $maxBytes,
            ));
        }
    }
}
