<?php

declare(strict_types=1);

namespace Pulsar\Tests\Unit\Integrity;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Pulsar\Tests\Support\Gates\GuardsGate;
use Pulsar\Tests\Unit\Integrity\Support\DeptracCoverage;
use Pulsar\Tests\Unit\Integrity\Support\ImportAnalyzer;
use Pulsar\Tests\Unit\Integrity\Support\ModuleBoundaryScanner;
use Pulsar\Tests\Unit\Integrity\Support\ModuleMap;
use Pulsar\Tests\Unit\Integrity\Support\ScannedSource;
use Pulsar\Tests\Unit\Integrity\Support\VendorPolicy;
use Pulsar\Tests\Unit\Integrity\Support\VisibilityClassifier;

use function array_diff_key;
use function array_flip;
use function count;
use function dirname;
use function file_get_contents;
use function implode;
use function is_array;
use function is_string;
use function json_decode;
use function sprintf;

use const DIRECTORY_SEPARATOR;
use const JSON_THROW_ON_ERROR;

/**
 * Module boundaries over every PSR-4 root the runtime autoloads from: no controller or view of another
 * module, imports of #[Api] types only, no adapter in a contract namespace, no vendor SDK in the core.
 * {@see ModuleBoundaryScanner} names each file's module.
 */
#[CoversNothing]
final class ArchitectureRulesTest extends TestCase
{
    /**
     * Root namespaces of frameworks production code must not import.
     *
     * Public so the negative test names the same list the rule enforces.
     *
     * @var list<string>
     */
    public const array COMPETITOR_PREFIXES = [
        'Symfony\\',
        'Illuminate\\',
        'Laravel\\',
        'Doctrine\\',
        'GuzzleHttp\\',
        'Monolog\\',
        'Laminas\\',
        'Zend\\',
        'Nette\\',
        'Yiisoft\\',
        'Cake\\',
        'Slim\\',
    ];

    /** Baseline: non-#[Api] classes known to be named across modules, with the reason. */
    public const string BASELINE_PATH = __DIR__ . '/architecture-baseline.json';

    /** Packages explicitly allowed in composer.json "require" (production deps). */
    private const array VENDOR_ALLOWLIST = [
        'php',
    ];

    /** Package prefix patterns allowed in composer.json "require". */
    private const array VENDOR_PREFIX_ALLOWLIST = [
        'ext-',
        'psr/',
    ];

    /** Package patterns explicitly forbidden (vendor SDK lock-in). */
    private const array VENDOR_DENYLIST = [
        'aws/',
        'google/',
        'azure/',
        'stripe/',
        'braintree/',
        'sentry/',
        'datadog/',
        'newrelic/',
        'bugsnag/',
        'twilio/',
        'sendgrid/',
    ];

    /** @var list<ScannedSource> */
    private static array $sources = [];

    private static string $rootDir;

    public static function setUpBeforeClass(): void
    {
        self::$rootDir = dirname(__DIR__, 3);
        self::$sources = ModuleBoundaryScanner::forRepository(self::$rootDir, self::COMPETITOR_PREFIXES)->sources();
    }

    #[Test]
    public function every_source_file_has_a_module_identity(): void
    {
        self::assertGreaterThan(2000, count(self::$sources), 'the scan reached too few files to have read the roots');

        $unresolved = ModuleBoundaryScanner::unresolvedModules(self::$sources);

        self::assertSame(
            [],
            $unresolved,
            "These files belong to no module the rules can name, so every boundary rule would read them as foreign:\n- "
            . implode("\n- ", $unresolved),
        );
    }

    #[Test]
    public function cross_module_controller_references_are_forbidden(): void
    {
        $violations = ModuleBoundaryScanner::controllerViolations(self::$sources);

        self::assertSame([], $violations, "Cross-module controller references found:\n- " . implode("\n- ", $violations));
    }

    #[Test]
    public function competitor_framework_imports_are_forbidden_in_production_code(): void
    {
        // Pulsar builds its own components; Psr\* interfaces are standards and allowed.
        // An undeclared transitive dependency here fatals on `composer install --no-dev`.
        $violations = [];

        foreach (self::$sources as $source) {
            foreach ($source->foreignReferences as $reference) {
                $violations[] = sprintf('%s imports %s', $source->relativePath, $reference);
            }
        }

        self::assertSame(
            [],
            $violations,
            'Production code must not import competitor frameworks. Reimplement natively or depend on '
            . "a PSR interface.\nFound:\n- " . implode("\n- ", $violations),
        );
    }

    #[Test]
    public function cross_module_view_references_are_forbidden(): void
    {
        $violations = ModuleBoundaryScanner::viewViolations(self::$sources);

        self::assertSame([], $violations, "Cross-module view references found:\n- " . implode("\n- ", $violations));
    }

    #[Test]
    public function cross_module_imports_must_target_public_api(): void
    {
        $imports = ModuleBoundaryScanner::crossModuleImports(self::$sources);
        $violations = [];

        foreach (array_diff_key($imports, array_flip(self::baselinedTargets())) as $target => $files) {
            $violations[] = sprintf('%s imported by %s', $target, implode(', ', $files));
        }

        self::assertSame(
            [],
            $violations,
            "Cross-module imports of non-#[Api] classes not in the baseline:\n- " . implode("\n- ", $violations)
            . "\n\nTo fix: add #[Api] to the target class, or move the import within the same module."
            . "\nTo baseline (last resort, with the reason): " . self::BASELINE_PATH,
        );
    }

    /**
     * A baseline entry whose violation is gone excuses the next one silently.
     */
    #[Test]
    public function the_baseline_has_no_stale_entries(): void
    {
        $stale = ModuleBoundaryScanner::staleBaselineEntries(
            ModuleBoundaryScanner::crossModuleImports(self::$sources),
            self::baselinedTargets(),
        );

        self::assertSame(
            [],
            $stale,
            'These baseline entries no longer correspond to a cross-module import; remove them from '
            . self::BASELINE_PATH . ":\n- " . implode("\n- ", $stale),
        );
    }

    #[Test]
    public function adapters_must_not_leak_into_contracts(): void
    {
        $violations = ModuleBoundaryScanner::contractAdapterViolations(self::$sources);

        self::assertSame([], $violations, "Adapter/provider classes leaked into contracts:\n- " . implode("\n- ", $violations));
    }

    #[Test]
    public function core_has_no_forbidden_vendor_dependencies(): void
    {
        $forbidden = self::vendorPolicy()->forbiddenRequirements(
            self::$rootDir . DIRECTORY_SEPARATOR . 'composer.json',
        );

        self::assertEmpty(
            $forbidden,
            "Core composer.json contains forbidden vendor SDK dependencies:\n- " . implode("\n- ", $forbidden),
        );
    }

    #[Test]
    public function deptrac_config_covers_all_extensions(): void
    {
        $coverage = new DeptracCoverage(self::$rootDir);

        self::assertNotSame(
            [],
            $coverage->extensionNamespaces(),
            'no extensions found at all — the check would pass vacuously',
        );

        $uncovered = $coverage->uncoveredExtensions(
            self::$rootDir . DIRECTORY_SEPARATOR . 'tools'
            . DIRECTORY_SEPARATOR . 'php' . DIRECTORY_SEPARATOR . 'deptrac.yaml',
        );

        self::assertEmpty(
            $uncovered,
            "Extensions not covered by Deptrac config (tools/php/deptrac.yaml):\n- "
            . implode("\n- ", $uncovered)
            . "\n\nAdd layers for each extension. See docs/ARCHITECTURE_RULES.md.",
        );
    }

    // ---------------------------------------------------------------
    // Fixture validation tests — prove the classifiers the rules use
    // ---------------------------------------------------------------

    #[Test]
    #[GuardsGate(
        gate: 'ArchitectureRulesTest::cross_module_imports_must_target_public_api',
        plants: 'a fixture importing another module\'s \\Internal\\ namespace',
    )]
    public function fixture_detects_internal_cross_module_import(): void
    {
        $fixturePath = __DIR__ . DIRECTORY_SEPARATOR . 'Fixture'
            . DIRECTORY_SEPARATOR . 'FakeInternalConsumer.php';
        $refs = ImportAnalyzer::extractReferences($fixturePath);

        self::assertContains('Pulsar\Cache\FrameworkCache', $refs);
        self::assertContains('Pulsar\Observability\Log\Sink\DeferredSink', $refs);

        // Both are #[Internal] — verify classifier catches them
        self::assertFalse(VisibilityClassifier::isCrossModuleSafe('Pulsar\Cache\FrameworkCache'));
        self::assertFalse(VisibilityClassifier::isCrossModuleSafe('Pulsar\Observability\Log\Sink\DeferredSink'));
    }

    #[Test]
    #[GuardsGate(
        gate: 'ArchitectureRulesTest::cross_module_controller_references_are_forbidden',
        plants: "a fixture in one module referencing another module's controller",
    )]
    public function fixture_detects_cross_module_controller_ref(): void
    {
        $fixturePath = __DIR__ . DIRECTORY_SEPARATOR . 'Fixture'
            . DIRECTORY_SEPARATOR . 'FakeControllerCrossRef.php';
        $refs = ImportAnalyzer::extractReferences($fixturePath);

        self::assertContains('Pulsar\Extension\Studio\Server\Controller\ApiController', $refs);
        self::assertTrue(ModuleMap::isController('Pulsar\Extension\Studio\Server\Controller\ApiController'));

        // Fixture is in Tests module, ApiController is in Studio — different modules
        self::assertFalse(ModuleMap::sameModule(
            'Pulsar\Tests\Unit\Integrity\Fixture\FakeControllerCrossRef',
            'Pulsar\Extension\Studio\Server\Controller\ApiController',
        ));
    }

    #[Test]
    #[GuardsGate(
        gate: 'ArchitectureRulesTest::adapters_must_not_leak_into_contracts',
        plants: 'a fixture placing an adapter inside a Contract namespace',
    )]
    public function fixture_detects_adapter_leak_in_contract(): void
    {
        $fixturePath = __DIR__ . DIRECTORY_SEPARATOR . 'Fixture'
            . DIRECTORY_SEPARATOR . 'FakeAdapterLeak.php';
        $refs = ImportAnalyzer::extractReferences($fixturePath);

        self::assertContains(
            'Pulsar\Extension\Payments\Internal\Infrastructure\Provider\NullProvider',
            $refs,
        );
        self::assertTrue(ModuleMap::isAdapter(
            'Pulsar\Extension\Payments\Internal\Infrastructure\Provider\NullProvider',
        ));
        self::assertTrue(ModuleMap::isContract(
            'Pulsar\Extension\Payments\Contracts\FakeAdapterLeak',
        ));
    }

    #[Test]
    #[GuardsGate(
        gate: 'ArchitectureRulesTest::cross_module_view_references_are_forbidden',
        plants: "a fixture in one module referencing another module's view",
    )]
    public function fixture_detects_cross_module_view_ref(): void
    {
        $fixturePath = __DIR__ . DIRECTORY_SEPARATOR . 'Fixture'
            . DIRECTORY_SEPARATOR . 'FakeViewCrossRef.php';
        $refs = ImportAnalyzer::extractReferences($fixturePath);

        self::assertContains('Pulsar\Extension\Studio\Server\View\ViewRenderer', $refs);
        self::assertTrue(ModuleMap::isView('Pulsar\Extension\Studio\Server\View\ViewRenderer'));
    }

    #[Test]
    #[GuardsGate(
        gate: 'ArchitectureRulesTest::cross_module_imports_must_target_public_api',
        plants: 'a fixture reaching a cross-module symbol by fully-qualified name rather than by import',
    )]
    public function fixture_detects_fully_qualified_reference(): void
    {
        $fixturePath = __DIR__ . DIRECTORY_SEPARATOR . 'Fixture'
            . DIRECTORY_SEPARATOR . 'FakeFullyQualifiedRef.php';
        $refs = ImportAnalyzer::extractReferences($fixturePath);

        self::assertContains(
            'Pulsar\Cache\FrameworkCache',
            $refs,
            'ImportAnalyzer must detect fully-qualified inline references (T_NAME_FULLY_QUALIFIED)',
        );
    }

    /**
     * The vendor rule, built from the lists this class declares, so the negative test
     * exercises the shipped policy rather than a restatement of it.
     */
    public static function vendorPolicy(): VendorPolicy
    {
        return new VendorPolicy(self::VENDOR_ALLOWLIST, self::VENDOR_PREFIX_ALLOWLIST, self::VENDOR_DENYLIST);
    }

    /**
     * The baselined targets; a missing or malformed baseline fails rather than excusing nothing.
     *
     * @return list<string>
     */
    public static function baselinedTargets(string $path = self::BASELINE_PATH): array
    {
        $content = file_get_contents($path);

        self::assertIsString($content, 'the architecture baseline is unreadable at ' . $path);

        /** @var mixed $data */
        $data = json_decode($content, true, 512, JSON_THROW_ON_ERROR);

        self::assertTrue(is_array($data), 'the architecture baseline is not a JSON object');

        $targets = [];

        foreach ($data as $target => $reason) {
            self::assertTrue(
                is_string($target) && is_string($reason) && $reason !== '',
                'every baseline entry must name a target and give its reason',
            );
            $targets[] = $target;
        }

        return $targets;
    }
}
