<?php

declare(strict_types=1);

namespace Pulsar\Tests\Unit\Tooling\Fixture\CoverageTarget;

use PHPUnit\Framework\Attributes\CoversClass;
use Pulsar\Tests\Unit\Tooling\Support\TemporaryTree;

/**
 * Planted: a class declared outside the coverage source as a coverage target.
 */
#[CoversClass(TemporaryTree::class)]
final class CoversATestHelper {}
