<?php

declare(strict_types=1);

namespace Pulsar\Tests\Unit\Tooling\Fixture\PerformanceBudget\Monotonic;

use PhpBench\Attributes\Iterations;
use PhpBench\Attributes\Revs;
use PhpBench\Attributes\Subject;
use PhpBench\Attributes\Warmup;
use RuntimeException;

/**
 * Fails unless the executor script timing it, the calling frame's file, reads a
 * monotonic clock.
 */
#[Revs(1)]
#[Iterations(1)]
#[Warmup(0)]
final class ExecutorClockBench
{
    #[Subject]
    public function benchTimedByAMonotonicClock(): void
    {
        $caller = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]['file'] ?? '';
        $script = $caller !== '' ? (string) file_get_contents($caller) : '';

        if (!str_contains($script, 'hrtime(true)') || str_contains($script, 'microtime(')) {
            throw new RuntimeException('benchmark timed by a wall clock: ' . $caller);
        }
    }
}
