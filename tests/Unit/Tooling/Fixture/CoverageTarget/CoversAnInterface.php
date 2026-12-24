<?php

declare(strict_types=1);

namespace Pulsar\Tests\Unit\Tooling\Fixture\CoverageTarget;

use PHPUnit\Framework\Attributes\CoversClass;
use Pulsar\Compliance\Evidence\EvidenceSourceInterface;

/**
 * Planted: an interface as a coverage target.
 */
#[CoversClass(EvidenceSourceInterface::class)]
final class CoversAnInterface {}
