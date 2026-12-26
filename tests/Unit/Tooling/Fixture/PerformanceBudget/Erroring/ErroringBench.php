<?php

declare(strict_types=1);

namespace Pulsar\Tests\Unit\Tooling\Fixture\PerformanceBudget\Erroring;

use PhpBench\Attributes\Assert;
use PhpBench\Attributes\Iterations;
use PhpBench\Attributes\Revs;
use PhpBench\Attributes\Subject;
use PhpBench\Attributes\Warmup;
use RuntimeException;

/**
 * A subject that dies, the way a breached memory budget does: the CI log must
 * name the failure, not just exit non-zero.
 */
#[Revs(1)]
#[Iterations(1)]
#[Warmup(0)]
final class ErroringBench
{
    public const string MESSAGE = 'planted subject failure 7f3a';

    #[Subject]
    #[Assert('mode(variant.time.avg) < 1 second')]
    public function benchThatThrows(): void
    {
        throw new RuntimeException(self::MESSAGE);
    }
}
