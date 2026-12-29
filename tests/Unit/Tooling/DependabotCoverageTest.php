<?php

declare(strict_types=1);

namespace Pulsar\Tests\Unit\Tooling;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function basename;
use function dirname;
use function file_get_contents;
use function glob;

/**
 * Dependabot does not discover vendor-bin/ trees: one without an entry is never proposed an update.
 */
#[CoversNothing]
final class DependabotCoverageTest extends TestCase
{
    #[Test]
    public function everyIsolatedDependencyTreeHasAnEntry(): void
    {
        $root = dirname(__DIR__, 3);
        $configuration = file_get_contents($root . '/.github/dependabot.yml');
        self::assertIsString($configuration);
        $manifests = glob($root . '/vendor-bin/*/composer.json');
        self::assertIsArray($manifests);
        self::assertNotEmpty($manifests);

        foreach ($manifests as $manifest) {
            $directory = '/vendor-bin/' . basename(dirname($manifest));
            self::assertStringContainsString("    directory: {$directory}\n", $configuration, "No entry for {$directory}");
        }
    }
}
