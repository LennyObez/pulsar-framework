<?php

declare(strict_types=1);

namespace Pulsar\Tests\Unit\Integrity\Support;

use Pulsar\Extensibility\ExtensionLoader;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

use function array_slice;
use function array_unique;
use function array_values;
use function basename;
use function count;
use function explode;
use function file_get_contents;
use function in_array;
use function is_array;
use function is_dir;
use function ksort;
use function realpath;
use function rtrim;
use function sprintf;
use function str_replace;
use function str_starts_with;
use function strlen;
use function substr;
use function token_get_all;
use function uksort;

use const DIRECTORY_SEPARATOR;
use const T_NAMESPACE;
use const T_WHITESPACE;

/**
 * Evaluates the module-boundary rules of ArchitectureRulesTest over the PSR-4 roots
 * the runtime autoloads from. A file's module is its namespace, else its root's; a
 * file whose module cannot be named is reported, never treated as moduleless.
 */
final readonly class ModuleBoundaryScanner
{
    private const string CORE_PREFIX = 'Pulsar\\';

    /**
     * Targets readable from every module: the vocabulary the rules are written in.
     *
     * @var list<string>
     */
    private const array ARCHITECTURE_METADATA = [
        'Pulsar\Api\Api',
        'Pulsar\Api\Internal',
        'Pulsar\Api\CompositionRoots',
    ];

    /** @var array<string, string> PSR-4 prefix => absolute directory, longest directory first */
    private array $roots;

    /**
     * @param array<string, string> $roots PSR-4 prefix (trailing `\`) => directory
     * @param list<string> $foreignPrefixes namespace roots collected separately from `Pulsar\*`
     */
    public function __construct(private string $repositoryRoot, array $roots, private array $foreignPrefixes = [])
    {
        $resolved = [];

        foreach ($roots as $prefix => $directory) {
            $real = realpath($directory);

            if ($real === false || !is_dir($real)) {
                throw new RuntimeException(sprintf('PSR-4 root %s points at %s, which is not a directory', $prefix, $directory));
            }

            $resolved[$prefix] = $real;
        }

        if ($resolved === []) {
            throw new RuntimeException('no PSR-4 root to scan');
        }

        uksort($resolved, static fn(string $a, string $b): int => strlen($resolved[$b]) <=> strlen($resolved[$a]));
        $this->roots = $resolved;
    }

    /**
     * The roots a repository's runtime autoloads first-party code from.
     *
     * @param list<string> $foreignPrefixes
     */
    public static function forRepository(string $repositoryRoot, array $foreignPrefixes = []): self
    {
        $roots = [self::CORE_PREFIX => $repositoryRoot . DIRECTORY_SEPARATOR . 'src'];
        $extensions = $repositoryRoot . DIRECTORY_SEPARATOR . 'extensions';

        if (is_dir($extensions)) {
            foreach (new ExtensionLoader()->discover([$extensions]) as $manifest) {
                foreach ($manifest->autoloadMap() as $prefix => $directory) {
                    if (is_dir($directory)) {
                        $roots[$prefix] = $directory;
                    }
                }
            }
        }

        return new self($repositoryRoot, $roots, $foreignPrefixes);
    }

    /**
     * Every PHP file under the roots, with its identity and what it references.
     *
     * @return list<ScannedSource>
     */
    public function sources(): array
    {
        $sources = [];
        $seen = [];

        foreach ($this->roots as $directory) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS));

            foreach ($files as $file) {
                if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                    continue;
                }

                $path = $file->getPathname();

                // A nested root's files are visited from the longest root first.
                if (isset($seen[$path])) {
                    continue;
                }

                $seen[$path] = true;
                $sources[] = $this->scan($path);
            }
        }

        return $sources;
    }

    private function scan(string $path): ScannedSource
    {
        $fqcn = self::declaredClassName($path);

        return new ScannedSource(
            path: $path,
            relativePath: $this->relative($path),
            fqcn: $fqcn,
            module: $fqcn !== null ? ModuleMap::moduleFor($fqcn) : $this->moduleFromLocation($path),
            references: array_values(array_unique([
                ...ImportAnalyzer::extractReferences($path),
                ...ImportAnalyzer::extractClassStringReferences($path),
            ])),
            foreignReferences: $this->foreignPrefixes === []
                ? []
                : ImportAnalyzer::extractReferencesWithPrefix($path, $this->foreignPrefixes),
        );
    }

    /**
     * Files whose module could not be named.
     *
     * @param list<ScannedSource> $sources
     *
     * @return list<string>
     */
    public static function unresolvedModules(array $sources): array
    {
        $unresolved = [];

        foreach ($sources as $source) {
            if ($source->module === null) {
                $unresolved[] = $source->relativePath;
            }
        }

        return $unresolved;
    }

    /**
     * Rule 1: a controller referenced from another module.
     *
     * @param list<ScannedSource> $sources
     *
     * @return list<string>
     */
    public static function controllerViolations(array $sources): array
    {
        return self::roleViolations($sources, ModuleMap::isController(...), 'controller');
    }

    /**
     * Rule 2: a view referenced from another module.
     *
     * @param list<ScannedSource> $sources
     *
     * @return list<string>
     */
    public static function viewViolations(array $sources): array
    {
        return self::roleViolations($sources, ModuleMap::isView(...), 'view');
    }

    /**
     * Rule 3: each non-#[Api] class imported across modules, with the files importing it.
     *
     * @param list<ScannedSource> $sources
     *
     * @return array<string, list<string>> target FQCN => importing files
     */
    public static function crossModuleImports(array $sources): array
    {
        $imports = [];

        foreach ($sources as $source) {
            if ($source->module === null || self::isExemptSource($source)) {
                continue;
            }

            foreach ($source->references as $reference) {
                if (
                    $source->module === ModuleMap::moduleFor($reference)
                    || in_array($reference, self::ARCHITECTURE_METADATA, true)
                    || VisibilityClassifier::isCrossModuleSafe($reference)
                ) {
                    continue;
                }

                $imports[$reference][] = $source->relativePath;
            }
        }

        ksort($imports);

        return $imports;
    }

    /**
     * Baseline entries that no longer correspond to a cross-module import.
     *
     * @param array<string, list<string>> $imports as returned by {@see crossModuleImports()}
     * @param list<string> $baselined
     *
     * @return list<string>
     */
    public static function staleBaselineEntries(array $imports, array $baselined): array
    {
        $stale = [];

        foreach ($baselined as $target) {
            if (!isset($imports[$target])) {
                $stale[] = $target;
            }
        }

        return $stale;
    }

    /**
     * Rule 4: an adapter or provider referenced from a contract.
     *
     * @param list<ScannedSource> $sources
     *
     * @return list<string>
     */
    public static function contractAdapterViolations(array $sources): array
    {
        $violations = [];

        foreach ($sources as $source) {
            if ($source->fqcn === null || !ModuleMap::isContract($source->fqcn)) {
                continue;
            }

            foreach ($source->references as $reference) {
                if (ModuleMap::isAdapter($reference)) {
                    $violations[] = sprintf('%s (contract) imports adapter/provider %s', $source->relativePath, $reference);
                }
            }
        }

        return $violations;
    }

    /**
     * @param list<ScannedSource> $sources
     * @param callable(string): bool $isRole
     *
     * @return list<string>
     */
    private static function roleViolations(array $sources, callable $isRole, string $role): array
    {
        $violations = [];

        foreach ($sources as $source) {
            if ($source->module === null || ($source->fqcn !== null && ModuleMap::isCompositionRoot($source->fqcn))) {
                continue;
            }

            foreach ($source->references as $reference) {
                if ($isRole($reference) && $source->module !== ModuleMap::moduleFor($reference)) {
                    $violations[] = sprintf('%s references %s %s (different module)', $source->relativePath, $role, $reference);
                }
            }
        }

        return $violations;
    }

    /**
     * Sources whose cross-module names are not dependencies: composition roots, and
     * the name lists of `CompositionRoots` and `ControlEvidenceGatherer`, which resolve nothing.
     */
    private static function isExemptSource(ScannedSource $source): bool
    {
        return ($source->fqcn !== null && ModuleMap::isCompositionRoot($source->fqcn))
            || $source->fqcn === 'Pulsar\Api\CompositionRoots'
            || $source->relativePath === 'src/Compliance/Evidence/ControlEvidenceGatherer.php';
    }

    /**
     * The module of a file that declares no namespace, from the PSR-4 root holding it.
     */
    private function moduleFromLocation(string $path): ?string
    {
        foreach ($this->roots as $prefix => $directory) {
            if (!str_starts_with($path, $directory . DIRECTORY_SEPARATOR)) {
                continue;
            }

            if ($prefix !== self::CORE_PREFIX) {
                return ModuleMap::moduleFor($prefix . 'Unnamed');
            }

            // Under `Pulsar\` the module is the first directory below the root; a
            // file at the root itself belongs to none.
            $segments = explode(DIRECTORY_SEPARATOR, substr($path, strlen($directory) + 1));

            return count($segments) > 1 ? ModuleMap::moduleFor(self::CORE_PREFIX . $segments[0] . '\\Unnamed') : null;
        }

        return null;
    }

    /**
     * With `/` on every system: a baseline and a report name a file the same way wherever they were made.
     */
    private function relative(string $path): string
    {
        $root = rtrim($this->repositoryRoot, '/\\') . DIRECTORY_SEPARATOR;
        $real = realpath($root);
        $base = $real === false ? $root : $real . DIRECTORY_SEPARATOR;

        return str_replace(DIRECTORY_SEPARATOR, '/', str_starts_with($path, $base) ? substr($path, strlen($base)) : $path);
    }

    /**
     * The class a file declares: its namespace and its file name, or null without a namespace.
     */
    private static function declaredClassName(string $path): ?string
    {
        $code = file_get_contents($path);

        if ($code === false) {
            throw new RuntimeException('could not read ' . $path);
        }

        $tokens = token_get_all($code);

        foreach ($tokens as $position => $token) {
            if (is_array($token) && $token[0] === T_NAMESPACE) {
                $namespace = self::namespaceAfter($tokens, $position);

                return $namespace === '' ? null : $namespace . '\\' . basename($path, '.php');
            }
        }

        return null;
    }

    /**
     * The name a `namespace` keyword introduces, empty for the global `namespace {`.
     *
     * @param list<array{int, string, int}|string> $tokens
     */
    private static function namespaceAfter(array $tokens, int $keyword): string
    {
        $namespace = '';

        foreach (array_slice($tokens, $keyword + 1) as $token) {
            if ($token === ';' || $token === '{') {
                break;
            }

            if (is_array($token) && $token[0] !== T_WHITESPACE) {
                $namespace .= $token[1];
            }
        }

        return $namespace;
    }
}
