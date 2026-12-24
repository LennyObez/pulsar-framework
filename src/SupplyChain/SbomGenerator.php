<?php

declare(strict_types=1);

namespace Pulsar\SupplyChain;

use NoDiscard;
use Pulsar\Api\Api;

use function array_filter;
use function array_map;
use function array_values;
use function bin2hex;
use function chr;
use function date;
use function is_array;
use function is_string;
use function ord;
use function preg_split;
use function random_bytes;
use function sprintf;
use function str_starts_with;
use function substr;
use function trim;

/**
 * Generates Software Bill of Materials in CycloneDX 1.5 JSON format.
 *
 * Required by DORA Art.28 and NIS2 Art.21(d).
 * @api
 */
#[Api(since: '1.0.0')]
final readonly class SbomGenerator
{
    /**
     * Generate an SBOM from parsed lock file data.
     *
     * @param array<string, mixed>|null $composerJson Parsed composer.json
     * @param array<string, mixed>|null $composerLock Parsed composer.lock
     * @param string $pnpmLockContents Raw pnpm-lock.yaml contents (empty if none)
     * @param string|null $rootVersion The root component's version, for a package whose
     *     composer.json carries none, as a package published from git should not; an
     *     empty string counts as none
     * @return array<string, mixed> CycloneDX 1.5 structure
     */
    #[NoDiscard]
    public function generate(
        ?array $composerJson,
        ?array $composerLock,
        string $pnpmLockContents = '',
        ?string $rootVersion = null,
    ): array {
        $components = [];

        if (is_array($composerLock)) {
            $components = [
                ...$this->extractComposerComponents($composerLock, 'packages', false),
                ...$this->extractComposerComponents($composerLock, 'packages-dev', true),
            ];
        }

        if ($pnpmLockContents !== '') {
            $components = [...$components, ...$this->extractPnpmComponents($pnpmLockContents)];
        }

        $projectName = self::declared($composerJson, 'name');
        $projectVersion = $rootVersion !== null && $rootVersion !== '' ? $rootVersion : self::declared($composerJson, 'version');

        return [
            'bomFormat' => 'CycloneDX',
            'specVersion' => '1.5',
            'serialNumber' => sprintf('urn:uuid:%s', self::generateUuidV4()),
            'version' => 1,
            'metadata' => [
                'timestamp' => date('c'),
                'tools' => [
                    [
                        'vendor' => 'Pulsar',
                        'name' => 'pulsar-sbom-generator',
                        'version' => '1.0.0',
                    ],
                ],
                'component' => [
                    'type' => 'framework',
                    'bom-ref' => $projectName,
                    'name' => $projectName,
                    'version' => $projectVersion,
                ],
            ],
            'components' => $components,
        ];
    }

    /**
     * A string the root composer.json declares, 'unknown' when it does not.
     *
     * @param array<string, mixed>|null $composerJson
     */
    private static function declared(?array $composerJson, string $key): string
    {
        /** @var mixed $value */
        $value = $composerJson[$key] ?? null;

        return is_string($value) ? $value : 'unknown';
    }

    /**
     * @param array<string, mixed> $lockData
     * @return list<array<string, mixed>>
     */
    private function extractComposerComponents(array $lockData, string $key, bool $isDev): array
    {
        /** @var list<array{name?: string, version?: string, license?: list<string>, authors?: list<array{name?: string}>, dist?: array{shasum?: string, reference?: string}}> $packages */
        $packages = is_array($lockData[$key] ?? null) ? $lockData[$key] : [];

        $components = [];

        foreach ($packages as $package) {
            $name = $package['name'] ?? null;
            $version = $package['version'] ?? null;

            if (!is_string($name) || !is_string($version)) {
                continue;
            }

            $component = [
                'type' => 'library',
                'bom-ref' => sprintf('pkg:composer/%s@%s', $name, $version),
                'name' => $name,
                'version' => $version,
                'purl' => sprintf('pkg:composer/%s@%s', $name, $version),
                'scope' => $isDev ? 'optional' : 'required',
            ];

            $licenses = $package['license'] ?? null;

            if (is_array($licenses)) {
                $stringLicenses = array_values(array_filter($licenses, 'is_string'));

                if ($stringLicenses !== []) {
                    $component['licenses'] = array_map(
                        static fn(string $id): array => ['license' => ['id' => $id]],
                        $stringLicenses,
                    );
                }
            }

            $authors = $package['authors'] ?? null;

            if (is_array($authors) && isset($authors[0]) && is_array($authors[0])) {
                $authorName = $authors[0]['name'] ?? null;

                if (is_string($authorName)) {
                    $component['supplier'] = ['name' => $authorName];
                }
            }

            $dist = $package['dist'] ?? null;

            if (is_array($dist)) {
                $shasum = $dist['shasum'] ?? null;
                $reference = $dist['reference'] ?? null;

                if (is_string($shasum) && $shasum !== '') {
                    $component['hashes'] = [['alg' => 'SHA-1', 'content' => $shasum]];
                } elseif (is_string($reference) && $reference !== '') {
                    $component['hashes'] = [['alg' => 'SHA-1', 'content' => $reference]];
                }
            }

            $components[] = $component;
        }

        return $components;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function extractPnpmComponents(string $contents): array
    {
        $components = [];
        // Normalize line endings (\R matches \r\n, \r and \n) so a CRLF lockfile
        // does not leave a "\r" that the blank-line/section-boundary checks below
        // would mistake for a non-indented top-level key.
        $lines = preg_split('/\R/', $contents) ?: [];
        $inPackages = false;

        foreach ($lines as $line) {
            if (trim($line) === 'packages:') {
                $inPackages = true;

                continue;
            }

            if ($inPackages && trim($line) !== '' && !str_starts_with($line, ' ') && !str_starts_with($line, "\t")) {
                $inPackages = false;

                continue;
            }

            if (!$inPackages) {
                continue;
            }

            if (preg_match('/^\s{2}[\'"]?(@?[^@\'"]+)@([^\'":]+)[\'"]?:/', $line, $matches) === 1) {
                $name = $matches[1];
                $version = $matches[2];

                $components[] = [
                    'type' => 'library',
                    'bom-ref' => sprintf('pkg:npm/%s@%s', $name, $version),
                    'name' => $name,
                    'version' => $version,
                    'purl' => sprintf('pkg:npm/%s@%s', $name, $version),
                    'scope' => 'optional',
                ];
            }
        }

        return $components;
    }

    private static function generateUuidV4(): string
    {
        $data = random_bytes(16);

        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);

        return sprintf(
            '%s-%s-%s-%s-%s',
            bin2hex(substr($data, 0, 4)),
            bin2hex(substr($data, 4, 2)),
            bin2hex(substr($data, 6, 2)),
            bin2hex(substr($data, 8, 2)),
            bin2hex(substr($data, 10, 6)),
        );
    }
}
