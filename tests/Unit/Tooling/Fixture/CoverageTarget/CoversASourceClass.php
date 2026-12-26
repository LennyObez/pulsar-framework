<?php

declare(strict_types=1);

namespace Pulsar\Tests\Unit\Tooling\Fixture\CoverageTarget;

use PHPUnit\Framework\Attributes\CoversClass;
use Pulsar\Compliance\Evidence\ControlEvidenceGatherer;

/**
 * The control: a class under the coverage source.
 */
#[CoversClass(ControlEvidenceGatherer::class)]
final class CoversASourceClass {}
