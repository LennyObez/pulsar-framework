<?php

declare(strict_types=1);

namespace Pulsar\Tests\Unit\Core;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Pulsar\Core\Version;
use Pulsar\Tests\Support\Program;

use function array_keys;
use function bin2hex;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function glob;
use function implode;
use function is_string;
use function json_decode;
use function mkdir;
use function random_bytes;
use function rmdir;
use function sys_get_temp_dir;
use function unlink;
use function var_export;

use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

#[CoversClass(Version::class)]
final class VersionTest extends TestCase
{
    #[Test]
    public function fullVersionIncludesPrerelease(): void
    {
        self::assertSame('1.0.0-rc.12', Version::full());
    }

    #[Test]
    public function shortVersionExcludesPrerelease(): void
    {
        $version = Version::short();

        self::assertSame(
            Version::MAJOR . '.' . Version::MINOR . '.' . Version::PATCH,
            $version,
        );
    }

    #[Test]
    public function versionConstantsAreCorrectTypes(): void
    {
        self::assertGreaterThanOrEqual(0, Version::MAJOR);
        self::assertGreaterThanOrEqual(0, Version::MINOR);
        self::assertGreaterThanOrEqual(0, Version::PATCH);
    }

    #[Test]
    public function currentVersionIsRc12(): void
    {
        self::assertSame(1, Version::MAJOR);
        self::assertSame(0, Version::MINOR);
        self::assertSame(0, Version::PATCH);
        self::assertSame('-rc.12', Version::PRERELEASE_SUFFIX);
        self::assertSame('1.0.0', Version::short());
        self::assertSame('1.0.0-rc.12', Version::full());
    }

    /**
     * The constants are the one declaration; a second one in composer.json is the
     * copy that drifts. `composer version:check` refuses it too, outside the suite.
     */
    #[Test]
    public function composerJsonDeclaresNoVersion(): void
    {
        $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);

        self::assertIsArray($manifest);
        self::assertArrayNotHasKey('version', $manifest, 'the release is the git tag, verified against Version.php');
    }

    /**
     * The checks run on a release of the line, and Composer refuses anything older.
     */
    #[Test]
    public function thePhpVersionIsTheOneOfTheManifestAndOfTheChecks(): void
    {
        $root = dirname(__DIR__, 3);

        self::assertStringStartsWith(Version::PHP_LINE . '.', Version::REQUIRED_PHP);
        self::assertSame('>=' . Version::REQUIRED_PHP, self::phpRequiredBy($root . '/composer.json'));
        self::assertStringStartsWith(Version::PHP_LINE . '.', (string) file_get_contents($root . '/.php-version'));
    }

    #[Test]
    public function everyBundledExtensionAsksForTheSamePhp(): void
    {
        $extensions = dirname(__DIR__, 3) . '/extensions';
        $manifests = [...(glob($extensions . '/*/composer.json') ?: []), ...(glob($extensions . '/*/*/composer.json') ?: [])];
        self::assertNotSame([], $manifests);

        foreach ($manifests as $manifest) {
            self::assertSame('^' . Version::PHP_LINE, self::phpRequiredBy($manifest), $manifest);
        }
    }

    private static function phpRequiredBy(string $manifest): ?string
    {
        $declared = json_decode((string) file_get_contents($manifest), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($declared);
        $required = $declared['require'] ?? [];
        self::assertIsArray($required);
        $php = $required['php'] ?? null;

        return is_string($php) ? $php : null;
    }

    /**
     * In a checkout of the framework, Composer knows a branch name, not a release.
     */
    #[Test]
    public function fullIsTheConstantsWhenTheFrameworkIsTheRootPackage(): void
    {
        self::assertSame('1.0.0-rc.12', self::fullWith('pulsar/framework', 'dev-main'));
    }

    #[Test]
    public function aDependencyReportsTheVersionComposerResolved(): void
    {
        self::assertSame('1.0.3', self::fullWith('acme/app', '1.0.3'));
    }

    #[Test]
    public function aTagSpelledWithVIsReportedWithoutIt(): void
    {
        self::assertSame('1.0.0', self::fullWith('acme/app', 'v1.0.0'));
        self::assertSame('1.0.1', self::fullWith('acme/app', 'V1.0.1'));
    }

    /**
     * A plugin's own vendor autoloader, registered first, is not the project's root.
     */
    #[Test]
    public function theDatasetListingTheFrameworkDecidesWhoIsRoot(): void
    {
        self::assertSame('1.0.3', self::fullAcross([['acme/plugin', null], ['acme/app', '1.0.3']]));
        self::assertSame('1.0.0-rc.12', self::fullAcross([['acme/plugin', null], ['pulsar/framework', 'dev-main']]));
    }

    /**
     * Another vendor tree may install another copy; the one this code was loaded from answers.
     */
    #[Test]
    public function theCopyThisCodeIsLoadedFromAnswers(): void
    {
        self::assertSame('1.0.3', self::fullAcross([['acme/tool', '2.0.0', sys_get_temp_dir()], ['acme/app', '1.0.3']]));
    }

    /**
     * Without an install path a dataset cannot say which copy it installed, so it answers for none.
     */
    #[Test]
    public function aDatasetWithoutAnInstallPathAnswersForNoCopy(): void
    {
        self::assertSame('1.0.0-rc.12', self::fullAcross([['acme/app', '9.9.9', '']]));
    }

    /**
     * A branch install reports the branch, as Composer resolved it.
     */
    #[Test]
    public function aBranchInstallReportsTheBranch(): void
    {
        self::assertSame('dev-main', self::fullWith('acme/app', 'dev-main'));
    }

    /**
     * `Version::full()` in a child loading InstalledVersions alone: with Composer's
     * ClassLoader present, it re-reads the real installed.php over any fixture.
     */
    private static function fullWith(string $rootName, string $frameworkVersion): string
    {
        return self::fullAcross([[$rootName, $frameworkVersion]]);
    }

    /**
     * `Version::full()` with one registered autoloader per dataset, in order; each
     * dataset is a root package name, the framework version it lists, if any, and
     * where it installed the framework (this checkout by default).
     *
     * @param list<array{0: string, 1: string|null, 2?: string}> $datasets
     */
    private static function fullAcross(array $datasets): string
    {
        $root = dirname(__DIR__, 3);
        $base = sys_get_temp_dir() . '/pulsar-version-' . bin2hex(random_bytes(6));
        $loaders = [];

        foreach ($datasets as $index => $dataset) {
            [$rootName, $frameworkVersion] = $dataset;
            $vendor = $base . '/' . $index . '/vendor';
            mkdir($vendor . '/composer', 0o700, true);
            $entry = ['pretty_version' => $frameworkVersion, 'version' => $frameworkVersion, 'reference' => null, 'type' => 'library', 'install_path' => $dataset[2] ?? $root, 'aliases' => [], 'dev_requirement' => false];

            // '' plants a dataset with no install_path at all, as older Composer wrote them.
            if (($dataset[2] ?? null) === '') {
                unset($entry['install_path']);
            }

            $versions = $frameworkVersion === null ? [] : ['pulsar/framework' => $entry];
            file_put_contents($vendor . '/composer/installed.php', '<?php return ' . var_export([
                'root' => ['name' => $rootName, 'pretty_version' => 'dev-main', 'version' => 'dev-main', 'reference' => null, 'type' => 'project', 'install_path' => $root, 'aliases' => [], 'dev' => true],
                'versions' => $versions,
            ], true) . ';');
            $loaders[$vendor] = null;
        }

        // A stand-in ClassLoader reporting the planted vendor directories as registered.
        $script = implode("\n", [
            'namespace Composer\Autoload { final class ClassLoader { public static function getRegisteredLoaders(): array { return ' . var_export($loaders, true) . '; } } }',
            'namespace { require ' . var_export($root . '/vendor/composer/InstalledVersions.php', true) . ';',
            'require ' . var_export($root . '/src/Core/Version.php', true) . ';',
            'echo Pulsar\Core\Version::full(); }',
        ]);

        // argv form: no shell, so the script is passed byte for byte on every platform.
        [$status, $stdout, $stderr] = Program::run([PHP_BINARY, '-r', $script]);

        foreach (array_keys($loaders) as $vendor) {
            unlink($vendor . '/composer/installed.php');
            rmdir($vendor . '/composer');
            rmdir($vendor);
            rmdir(dirname($vendor));
        }

        rmdir($base);

        self::assertSame(0, $status, $stdout . $stderr);

        return $stdout;
    }
}
