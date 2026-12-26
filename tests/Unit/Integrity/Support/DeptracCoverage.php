<?php

declare(strict_types=1);

namespace Pulsar\Tests\Unit\Integrity\Support;

use Pulsar\Extensibility\ExtensionLoader;
use RuntimeException;
use Symfony\Component\Yaml\Yaml;

use function array_keys;
use function is_array;
use function is_dir;
use function is_string;
use function ksort;
use function str_replace;
use function str_starts_with;

use const DIRECTORY_SEPARATOR;

/**
 * Which extensions, among the manifests the runtime discovers, tools/php/deptrac.yaml leaves out: Deptrac
 * does not analyse such an extension and does not say so. One is covered when a layer collector's
 * pattern starts with its declared namespace; a mention in a comment does not count.
 */
final readonly class DeptracCoverage
{
    public function __construct(private string $root) {}

    /**
     * Every extension namespace prefix the manifests under extensions/ declare.
     *
     * @return array<string, string> namespace prefix (trailing `\`) => extension name
     */
    public function extensionNamespaces(): array
    {
        $directory = $this->root . DIRECTORY_SEPARATOR . 'extensions';

        if (!is_dir($directory)) {
            return [];
        }

        $namespaces = [];

        foreach (new ExtensionLoader()->discover([$directory]) as $manifest) {
            foreach (array_keys($manifest->autoloadMap()) as $prefix) {
                $namespaces[$prefix] = $manifest->name;
            }
        }

        ksort($namespaces);

        return $namespaces;
    }

    /**
     * Extensions whose namespace no Deptrac layer collects.
     *
     * @return list<string> extension names
     */
    public function uncoveredExtensions(string $configPath): array
    {
        $patterns = self::collectorPatterns($configPath);
        $uncovered = [];

        foreach ($this->extensionNamespaces() as $prefix => $name) {
            $expected = '^' . str_replace('\\', '\\\\', $prefix);
            $covered = false;

            foreach ($patterns as $pattern) {
                if (str_starts_with($pattern, $expected)) {
                    $covered = true;

                    break;
                }
            }

            if (!$covered) {
                $uncovered[] = $name;
            }
        }

        return $uncovered;
    }

    /**
     * The `value` of every collector of every layer.
     *
     * @return list<string>
     */
    private static function collectorPatterns(string $configPath): array
    {
        /** @var mixed $config */
        $config = Yaml::parseFile($configPath);
        $layers = is_array($config) && is_array($config['deptrac'] ?? null) ? $config['deptrac']['layers'] ?? null : null;

        if (!is_array($layers)) {
            throw new RuntimeException($configPath . ' declares no deptrac.layers');
        }

        $patterns = [];

        foreach ($layers as $layer) {
            $patterns = [...$patterns, ...self::positivePatterns(is_array($layer) ? $layer['collectors'] ?? [] : [])];
        }

        return $patterns;
    }

    /**
     * Patterns a list of collectors selects by, descending into a bool collector's
     * `must` and `any_of` branches; `must_not` excludes and never counts as coverage.
     *
     * @return list<string>
     */
    private static function positivePatterns(mixed $collectors): array
    {
        $patterns = [];

        foreach (is_array($collectors) ? $collectors : [] as $collector) {
            if (!is_array($collector)) {
                continue;
            }

            $value = $collector['value'] ?? null;

            if (is_string($value)) {
                $patterns[] = $value;
            }

            $patterns = [
                ...$patterns,
                ...self::positivePatterns($collector['must'] ?? []),
                ...self::positivePatterns($collector['any_of'] ?? []),
            ];
        }

        return $patterns;
    }
}
