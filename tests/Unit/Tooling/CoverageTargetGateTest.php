<?php

declare(strict_types=1);

namespace Pulsar\Tests\Unit\Tooling;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Pulsar\Tests\Unit\Tooling\Fixture\CoverageTarget\CoversAnInterface;
use Pulsar\Tests\Unit\Tooling\Fixture\CoverageTarget\CoversASourceClass;
use Pulsar\Tests\Unit\Tooling\Fixture\CoverageTarget\CoversATestHelper;
use Pulsar\Tests\Unit\Tooling\Support\CoverageTargets;

use function array_merge;
use function count;
use function implode;

/**
 * Every `#[CoversClass]` target is one the coverage run can map; PHPUnit reports an
 * unmappable one only while collecting coverage.
 */
#[CoversNothing]
final class CoverageTargetGateTest extends TestCase
{
    private const string PHPUNIT_XML = __DIR__ . '/../../../tools/php/phpunit.xml';

    #[Test]
    public function everyCoverageTargetInTheSuiteIsMappable(): void
    {
        $targets = new CoverageTargets(self::PHPUNIT_XML);
        $classes = CoverageTargets::testClasses(self::PHPUNIT_XML);
        $rejected = [];

        foreach ($classes as $class) {
            $rejected = array_merge($rejected, $targets->rejectedTargetsOf($class));
        }

        self::assertGreaterThan(1000, count($classes), 'the scan found too few test classes to have read the suites');
        self::assertSame([], $rejected, "The coverage run would reject these targets:\n" . implode("\n", $rejected));
    }

    /**
     * The planted defects, and a control the same check must accept.
     */
    #[Test]
    public function itRejectsAnInterfaceAndAClassOutsideTheSourceButAcceptsASourceClass(): void
    {
        $targets = new CoverageTargets(self::PHPUNIT_XML);

        self::assertStringContainsString('an interface', implode("\n", $targets->rejectedTargetsOf(CoversAnInterface::class)));
        self::assertStringContainsString('outside every <source>', implode("\n", $targets->rejectedTargetsOf(CoversATestHelper::class)));
        self::assertSame([], $targets->rejectedTargetsOf(CoversASourceClass::class));
    }
}
