<?php

declare(strict_types=1);

/**
 * Generate a CycloneDX 1.5 SBOM (Software Bill of Materials).
 *
 * Usage:
 *   php scripts/generate_sbom.php [output-path]
 *
 * Default output: sbom.json in the project root.
 *
 * The documented entry point (docs/compliance-ccf.md); the CI provenance workflow
 * calls tools/sbom/generate-sbom.php. Both run {@see SbomGenerator}, so the SBOM a
 * human generates is the one CI attests.
 */

use Pulsar\Core\Version;
use Pulsar\SupplyChain\SbomGenerator;

require_once dirname(__DIR__) . '/vendor/autoload.php';

/**
 * Read a JSON object, failing loudly rather than handing null to the generator. The JsonDocument of the
 * sibling dev scripts cannot serve here: it is autoload-dev, and compliance operators
 * (docs/compliance-ccf.md) run this command on a production checkout installed with --no-dev.
 *
 * @return array<string, mixed>
 */
function sbom_read_object(string $path): array
{
    $contents = file_get_contents($path);

    if ($contents === false) {
        fwrite(STDERR, "Cannot read {$path}\n");

        exit(1);
    }

    /** @var mixed $decoded */
    $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);

    if (!is_array($decoded)) {
        fwrite(STDERR, "{$path} did not decode to a JSON object\n");

        exit(1);
    }

    $object = [];

    /** @var mixed $value */
    foreach ($decoded as $key => $value) {
        if (is_string($key)) {
            $object[$key] = $value;
        }
    }

    return $object;
}

/**
 * The first positional argument, per the documented usage; $arguments[0] is the script itself.
 *
 * @param list<string> $arguments
 */
function sbom_output_path(array $arguments, string $default): string
{
    foreach (array_slice($arguments, 1) as $argument) {
        if (is_string($argument) && !str_starts_with($argument, '-')) {
            return $argument;
        }
    }

    return $default;
}

(static function (array $arguments): void {
    $projectRoot = dirname(__DIR__);
    $outputPath = sbom_output_path($arguments, $projectRoot . '/sbom.json');

    $composerJsonPath = $projectRoot . '/composer.json';
    $composerLockPath = $projectRoot . '/composer.lock';
    $pnpmLockPath = $projectRoot . '/pnpm-lock.yaml';

    if (!is_file($composerLockPath)) {
        fwrite(STDERR, "composer.lock not found at: {$composerLockPath}\n");

        exit(1);
    }

    $composerJson = is_file($composerJsonPath)
        ? sbom_read_object($composerJsonPath)
        : null;

    $composerLock = sbom_read_object($composerLockPath);

    $pnpmLockContents = is_file($pnpmLockPath)
        ? (string) file_get_contents($pnpmLockPath)
        : '';

    $sbom = new SbomGenerator()->generate($composerJson, $composerLock, $pnpmLockContents, Version::full());

    $json = json_encode($sbom, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

    file_put_contents($outputPath, $json . "\n");

    $components = $sbom['components'] ?? [];
    fprintf(STDOUT, "SBOM generated: %s (%d components)\n", $outputPath, is_array($components) ? count($components) : 0);
})($argv ?? []);
