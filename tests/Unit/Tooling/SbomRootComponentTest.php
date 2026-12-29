<?php

declare(strict_types=1);

namespace Pulsar\Tests\Unit\Tooling;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Pulsar\Core\Version;
use Pulsar\Tests\Unit\Tooling\Support\PlantsDefectsForGates;

use function chmod;
use function file_get_contents;
use function is_file;
use function is_readable;
use function json_decode;
use function str_contains;
use function var_export;

use const JSON_THROW_ON_ERROR;

/**
 * Both SBOM entry points name the framework at its declared version for the root
 * component, whether or not composer.json carries one. The documented one also refuses
 * a lock file it cannot use.
 */
#[CoversNothing]
final class SbomRootComponentTest extends TestCase
{
    use PlantsDefectsForGates;

    protected function tearDown(): void
    {
        $this->assertNothingWasLeftBehind();
    }

    #[Test]
    #[TestWith(['tools/sbom/generate-sbom.php', '--output='])]
    #[TestWith(['scripts/generate_sbom.php', ''])]
    public function theRootComponentIsTheFrameworkAtItsDeclaredVersion(string $script, string $outputArgument): void
    {
        $output = $this->plantTree('sbom') . '/sbom.cdx.json';

        [$status, $stdout, $stderr] = $this->runGate([$script, $outputArgument . $output]);

        self::assertSame(0, $status, $stdout . $stderr);

        $sbom = json_decode((string) file_get_contents($output), true, 64, JSON_THROW_ON_ERROR);

        self::assertIsArray($sbom);
        self::assertIsArray($sbom['metadata'] ?? null);
        self::assertIsArray($sbom['metadata']['component'] ?? null);
        self::assertSame(Version::PACKAGE_NAME, $sbom['metadata']['component']['name'] ?? null);
        // The constants, not Version::full(): the test must not share the code it checks.
        self::assertSame(
            Version::MAJOR . '.' . Version::MINOR . '.' . Version::PATCH . Version::PRERELEASE_SUFFIX,
            $sbom['metadata']['component']['version'] ?? null,
        );
    }

    /**
     * An option is not a path: with no positional argument the SBOM goes to the project root.
     */
    #[Test]
    public function withoutAPathTheSbomGoesToTheProjectRoot(): void
    {
        $tree = $this->plantProject('{}');

        [$status, $stdout, $stderr] = $this->runGate([$tree . '/scripts/generate_sbom.php', '--verbose'], $tree);

        self::assertSame(0, $status, $stdout . $stderr);
        self::assertStringContainsString('(0 components)', $stdout);
        self::assertFileExists($tree . '/sbom.json');
        self::assertFileDoesNotExist($tree . '/--verbose', 'an option was taken for the output path');
    }

    /**
     * Read as a project without dependencies, it would give an SBOM that is empty and valid.
     */
    #[Test]
    public function aLockFileHoldingNoObjectIsRefused(): void
    {
        $tree = $this->plantProject('"packages"');

        [$status, $stdout, $stderr] = $this->runGate([$tree . '/scripts/generate_sbom.php'], $tree);

        self::assertSame(1, $status, $stdout . $stderr);
        self::assertStringContainsString('composer.lock did not decode to a JSON object', $stderr);
        self::assertFileDoesNotExist($tree . '/sbom.json');
    }

    /**
     * Root reads a file of mode 000, and then gets the SBOM of an empty lock file.
     */
    #[Test]
    public function aLockFileThatCannotBeReadIsRefused(): void
    {
        $tree = $this->plantProject('{}');
        $lock = $tree . '/composer.lock';
        chmod($lock, 0o000);
        $readable = is_readable($lock);

        [$status, $stdout, $stderr] = $this->runGate([$tree . '/scripts/generate_sbom.php'], $tree);
        chmod($lock, 0o600);

        self::assertSame($readable ? 0 : 1, $status, $stdout . $stderr);
        self::assertSame(!$readable, str_contains($stderr, 'Cannot read '), $stderr);
        self::assertSame($readable, is_file($tree . '/sbom.json'));
    }

    /**
     * A project holding a copy of the script, which reads the files of the project it stands in.
     */
    private function plantProject(string $lock): string
    {
        $tree = $this->plantTree('sbom-project');
        $script = (string) file_get_contents($this->repositoryRoot() . '/scripts/generate_sbom.php');

        $this->plantFile($tree, 'scripts/generate_sbom.php', $script);
        $this->plantFile($tree, 'vendor/autoload.php', '<?php require ' . var_export($this->repositoryRoot() . '/vendor/autoload.php', true) . ";\n");
        $this->plantFile($tree, 'composer.lock', $lock);

        return $tree;
    }
}
