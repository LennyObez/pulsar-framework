<?php

declare(strict_types=1);

namespace Pulsar\Tests\Unit\Integrity\Negative;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use Pulsar\Tests\Support\FilesystemTestCase;
use Pulsar\Tests\Support\Gates\GuardsGate;
use Pulsar\Tests\Unit\Integrity\ArchitectureRulesTest;
use Pulsar\Tests\Unit\Integrity\Support\DeptracCoverage;
use Pulsar\Tests\Unit\Integrity\Support\ImportAnalyzer;
use Pulsar\Tests\Unit\Integrity\Support\ModuleBoundaryScanner;
use Pulsar\Tests\Unit\Integrity\Support\PlantsFiles;
use Pulsar\Tests\Unit\Integrity\Support\ScannedSource;

use function implode;
use function is_dir;
use function json_encode;
use function mkdir;

use const JSON_THROW_ON_ERROR;

/**
 * The architecture rules, watched refusing on planted trees.
 *
 * The module-boundary rules run through the same {@see ModuleBoundaryScanner} as
 * ArchitectureRulesTest, over planted PSR-4 roots.
 */
#[CoversNothing]
#[GuardsGate(
    gate: 'ArchitectureRulesTest::cross_module_imports_must_target_public_api',
    plants: 'a namespaced file importing another module\'s #[Internal] class, and a namespace-less migration importing another extension\'s internal class',
)]
#[GuardsGate(
    gate: 'ArchitectureRulesTest::every_source_file_has_a_module_identity',
    plants: 'a namespace-less file at the root of src/, which belongs to no module',
)]
#[GuardsGate(
    gate: 'ArchitectureRulesTest::the_baseline_has_no_stale_entries',
    plants: 'a baseline entry naming a target nothing imports any more',
)]
#[GuardsGate(
    gate: 'ArchitectureRulesTest::competitor_framework_imports_are_forbidden_in_production_code',
    plants: 'a production file importing Symfony, Illuminate and Doctrine',
)]
#[GuardsGate(
    gate: 'ArchitectureRulesTest::core_has_no_forbidden_vendor_dependencies',
    plants: 'a composer manifest requiring aws/aws-sdk-php and sentry/sdk',
)]
#[GuardsGate(
    gate: 'ArchitectureRulesTest::deptrac_config_covers_all_extensions',
    plants: 'an extension with a src/ tree that the Deptrac configuration never names',
)]
final class ArchitectureRulesRefusesTest extends FilesystemTestCase
{
    use PlantsFiles;

    #[Test]
    public function itRefusesAProductionFileImportingACompetitorFramework(): void
    {
        // The incident the rule was written after: Symfony's Filesystem in production,
        // with no composer `require` entry, which fatals on `composer install --no-dev`.
        $file = $this->plant($this->tempDirectory, 'src/Storage/LocalDisk.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Pulsar\Storage;

            use Doctrine\DBAL\Connection;
            use Illuminate\Support\Collection;
            use Psr\Log\LoggerInterface;
            use Pulsar\Config\Environment;
            use Symfony\Component\Filesystem\Filesystem;

            final class LocalDisk
            {
                public function __construct(
                    private Filesystem $filesystem,
                    private Collection $items,
                    private Connection $connection,
                    private LoggerInterface $logger,
                    private Environment $environment,
                ) {
                }
            }
            PHP);

        $foreign = ImportAnalyzer::extractReferencesWithPrefix($file, ArchitectureRulesTest::COMPETITOR_PREFIXES);

        self::assertContains(
            'Symfony\\Component\\Filesystem\\Filesystem',
            $foreign,
            'The competitor-framework rule stayed silent on production code importing '
            . 'Symfony. What ships when it stays silent is what already shipped: '
            . "Symfony's Filesystem used in src/ with no entry in composer.json's require "
            . 'block, which fatals on `composer install --no-dev` in every consumer that '
            . 'installs Pulsar for production. The rule was green over an empty list the '
            . 'whole time, because the analyser it reads discards every name that is not '
            . 'Pulsar\\*. It reported: [' . implode(', ', $foreign) . ']',
        );
        self::assertContains('Illuminate\\Support\\Collection', $foreign);
        self::assertContains('Doctrine\\DBAL\\Connection', $foreign);
    }

    /**
     * PSR interfaces are standards, not frameworks, and first-party names are the point.
     * A rule that reported those would be unusable on the first file it met.
     */
    #[Test]
    public function itIsSilentOnStandardsAndOnFirstPartyImports(): void
    {
        $file = $this->plant($this->tempDirectory, 'src/Storage/RemoteDisk.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Pulsar\Storage;

            use Psr\Log\LoggerInterface;
            use Pulsar\Config\Environment;

            final class RemoteDisk
            {
                public function __construct(
                    private LoggerInterface $logger,
                    private Environment $environment,
                ) {
                }
            }
            PHP);

        self::assertSame(
            [],
            ImportAnalyzer::extractReferencesWithPrefix($file, ArchitectureRulesTest::COMPETITOR_PREFIXES),
        );

        // And the Pulsar-only scan must still behave exactly as it did, since every other
        // rule in ArchitectureRulesTest reads it.
        self::assertSame(['Pulsar\\Config\\Environment'], ImportAnalyzer::extractReferences($file));
    }

    #[Test]
    public function itRefusesAVendorSdkInTheProductionRequireBlock(): void
    {
        $manifest = $this->plant($this->tempDirectory, 'composer.json', <<<'JSON'
            {
              "require": {
                "php": ">=8.5.0",
                "psr/log": "^3.0",
                "ext-json": "*",
                "aws/aws-sdk-php": "^3.0",
                "sentry/sdk": "^4.0"
              }
            }
            JSON);

        $forbidden = ArchitectureRulesTest::vendorPolicy()->forbiddenRequirements($manifest);

        self::assertCount(
            2,
            $forbidden,
            'The vendor rule stayed silent on SDKs in the framework\'s own require block. '
            . 'What ships when it stays silent is lock-in the extension system exists to '
            . 'prevent: every application installing Pulsar also installs that SDK, its '
            . 'transitive tree and its release cadence, whether or not it ever calls the '
            . 'service. It reported: [' . implode(', ', $forbidden) . ']',
        );
        self::assertStringContainsString('aws/aws-sdk-php', implode(' ', $forbidden));
        self::assertStringContainsString('sentry/sdk', implode(' ', $forbidden));
    }

    #[Test]
    public function itIsSilentOnAManifestOfStandardsOnly(): void
    {
        $manifest = $this->plant($this->tempDirectory, 'clean.json', <<<'JSON'
            {
              "require": {
                "php": ">=8.5.0",
                "psr/log": "^3.0",
                "psr/container": "^2.0",
                "ext-json": "*"
              }
            }
            JSON);

        self::assertSame([], ArchitectureRulesTest::vendorPolicy()->forbiddenRequirements($manifest));
    }

    /**
     * An extension outside deptrac.yaml is not reported by Deptrac as unanalysed. It is
     * simply not analysed, and `deptrac analyse` is green over it — so this rule is the
     * only thing standing between an unanalysed extension and a merge.
     */
    #[Test]
    public function itRefusesAnExtensionTheDeptracConfigNeverNames(): void
    {
        $this->plantExtension('extensions/tickets', 'pulsar/tickets', 'Pulsar\Extension\Tickets\TicketsExtension');
        $this->plantExtension('extensions/social-sso', 'pulsar/social-sso', 'Pulsar\Extension\SocialSso\SocialSsoExtension');
        $this->plantExtension('extensions/compliance/fhir', 'pulsar/fhir', 'Pulsar\Extension\Fhir\FhirExtension');

        // Fhir is named only in a comment and under must_not: neither collects it.
        $config = $this->plant($this->tempDirectory, 'deptrac.yaml', <<<'YAML'
            deptrac:
              layers:
                # Pulsar\\Extension\\Fhir is listed nowhere below
                - name: Tickets
                  collectors:
                    - type: bool
                      must:
                        - type: classLike
                          value: ^Pulsar\\Extension\\Tickets\\.*
                      must_not:
                        - type: classLike
                          value: ^Pulsar\\Extension\\Fhir\\.*
            YAML);

        $uncovered = new DeptracCoverage($this->tempDirectory)->uncoveredExtensions($config);

        self::assertSame(
            ['pulsar/fhir', 'pulsar/social-sso'],
            $uncovered,
            'The Deptrac-coverage rule stayed silent on an extension the configuration '
            . 'never names. What ships when it stays silent is an entire extension sitting '
            . 'outside the structural boundary gate while that gate reports green — Deptrac '
            . 'does not announce what it was not asked to analyse. It reported: ['
            . implode(', ', $uncovered) . ']',
        );
    }

    #[Test]
    public function itIsSilentWhenEveryExtensionIsNamed(): void
    {
        $this->plantExtension('extensions/tickets', 'pulsar/tickets', 'Pulsar\Extension\Tickets\TicketsExtension');
        $this->plantExtension('extensions/opentelemetry', 'pulsar/opentelemetry', 'Pulsar\Extension\OpenTelemetry\OtelExtension');
        $this->plantExtension('extensions/compliance/fhir', 'pulsar/fhir', 'Pulsar\Extension\Fhir\FhirExtension');

        $config = $this->plant($this->tempDirectory, 'deptrac.yaml', <<<'YAML'
            deptrac:
              layers:
                - name: Tickets
                  collectors:
                    - type: classLike
                      value: ^Pulsar\\Extension\\Tickets\\.*
                - name: OpenTelemetry
                  collectors:
                    - type: classLike
                      value: ^Pulsar\\Extension\\OpenTelemetry\\.*
                - name: Fhir
                  collectors:
                    - type: bool
                      must:
                        - type: classLike
                          value: ^Pulsar\\Extension\\Fhir\\
            YAML);

        $coverage = new DeptracCoverage($this->tempDirectory);

        self::assertCount(3, $coverage->extensionNamespaces(), 'the fixture extensions, nested one included, were not found');
        self::assertSame(
            [],
            $coverage->uncoveredExtensions($config),
            'the rule reported an extension the configuration does collect: the namespace comes '
            . 'from the manifest, so opentelemetry is OpenTelemetry and fhir is found one level down',
        );
    }

    /**
     * Rule 3 on a namespaced file: another module's internal class refused, an #[Api] one not.
     */
    #[Test]
    public function itRefusesACrossModuleImportOfAnInternalClass(): void
    {
        $this->plant($this->tempDirectory, 'src/Billing/Ledger.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Pulsar\Billing;

            use Pulsar\Cache\FrameworkCache;
            use Pulsar\Http\Message\Response;

            final class Ledger
            {
                public function __construct(private FrameworkCache $cache, private Response $response) {}
            }
            PHP);

        $imports = ModuleBoundaryScanner::crossModuleImports($this->scan());

        self::assertSame(
            ['Pulsar\Cache\FrameworkCache' => ['src/Billing/Ledger.php']],
            $imports,
            'rule 3 must refuse the #[Internal] FrameworkCache imported from another module and '
            . 'stay silent on the #[Api] Response',
        );
    }

    /**
     * The attribute of a trait says whether other modules may use it, as that of a class does.
     */
    #[Test]
    public function itJudgesATraitByItsAttribute(): void
    {
        $this->plant($this->tempDirectory, 'src/Billing/Store.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Pulsar\Billing;

            use Pulsar\Event\Internal\ClassHierarchyResolveTrait;
            use Pulsar\Security\Session\Handler\SessionHandlerDefaults;

            final class Store
            {
                use ClassHierarchyResolveTrait;
                use SessionHandlerDefaults;
            }
            PHP);

        self::assertSame(
            ['Pulsar\Event\Internal\ClassHierarchyResolveTrait' => ['src/Billing/Store.php']],
            ModuleBoundaryScanner::crossModuleImports($this->scan()),
        );
    }

    /**
     * A file without a namespace takes the module of the PSR-4 root that holds it.
     */
    #[Test]
    public function itGivesANamespaceLessFileItsExtensionsIdentity(): void
    {
        $this->plantExtension('extensions/alpha', 'pulsar/alpha', 'Pulsar\Extension\Alpha\AlphaExtension');
        $this->plantExtension('extensions/group/beta', 'pulsar/beta', 'Pulsar\Extension\Beta\BetaExtension');

        $migration = <<<'PHP'
            <?php

            declare(strict_types=1);

            use Pulsar\Extension\Alpha\Internal\Schema;

            return new class {
                public function up(Schema $schema): void {}
            };
            PHP;

        $this->plant($this->tempDirectory, 'extensions/alpha/src/Migration/001_create_alpha.php', $migration);
        $this->plant($this->tempDirectory, 'extensions/group/beta/src/Migration/001_create_beta.php', $migration);

        $sources = $this->scan();
        $imports = ModuleBoundaryScanner::crossModuleImports($sources);

        self::assertSame([], ModuleBoundaryScanner::unresolvedModules($sources));
        self::assertSame(
            ['Pulsar\Extension\Alpha\Internal\Schema' => ['extensions/group/beta/src/Migration/001_create_beta.php']],
            $imports,
            'the same import must be silent inside alpha and refused from the nested beta extension: '
            . 'a file without a namespace that read as belonging to no module would be refused in both',
        );
    }

    /**
     * A file whose module cannot be named is reported, never read as foreign or as exempt.
     */
    #[Test]
    public function itReportsAFileWhoseModuleCannotBeNamed(): void
    {
        $this->plant($this->tempDirectory, 'src/Billing/Ledger.php', "<?php\n\nnamespace Pulsar\\Billing;\n\nfinal class Ledger {}\n");
        $this->plant($this->tempDirectory, 'src/bootstrap.php', "<?php\n\nreturn [];\n");

        self::assertSame(['src/bootstrap.php'], ModuleBoundaryScanner::unresolvedModules($this->scan()));
    }

    /**
     * A baseline entry outliving its violation is refused.
     */
    #[Test]
    public function itRefusesABaselineEntryWhoseViolationIsGone(): void
    {
        $imports = ['Pulsar\Cache\FrameworkCache' => ['src/Billing/Ledger.php']];

        self::assertSame(
            ['Pulsar\Gone\Helper'],
            ModuleBoundaryScanner::staleBaselineEntries($imports, ['Pulsar\Cache\FrameworkCache', 'Pulsar\Gone\Helper']),
        );
        self::assertSame([], ModuleBoundaryScanner::staleBaselineEntries($imports, ['Pulsar\Cache\FrameworkCache']));
    }

    /**
     * @return list<ScannedSource>
     */
    private function scan(): array
    {
        if (!is_dir($this->tempDirectory . '/src')) {
            mkdir($this->tempDirectory . '/src', 0o700, true);
        }

        return ModuleBoundaryScanner::forRepository($this->tempDirectory)->sources();
    }

    private function plantExtension(string $directory, string $name, string $extensionClass): void
    {
        $this->plant(
            $this->tempDirectory,
            $directory . '/pulsar.json',
            json_encode([
                'name' => $name,
                'version' => '1.0.0',
                'extension_class' => $extensionClass,
                'pulsar' => ['min_version' => '1.0.0'],
            ], JSON_THROW_ON_ERROR),
        );
        $this->plant($this->tempDirectory, $directory . '/src/.keep', '');
    }
}
