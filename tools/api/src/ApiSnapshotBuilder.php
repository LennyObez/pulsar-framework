<?php

declare(strict_types=1);

namespace Pulsar\Tooling\Api;

use Pulsar\Api\Api;
use Pulsar\Api\Internal;
use Pulsar\Support\ReflectionTypeName;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionClassConstant;
use ReflectionMethod;
use SplFileInfo;

use function array_diff;
use function array_diff_key;
use function array_intersect_key;
use function array_keys;
use function array_values;
use function class_exists;
use function count;
use function enum_exists;
use function file_get_contents;
use function interface_exists;
use function is_dir;
use function preg_match;
use function trait_exists;

/**
 * Builds the public API snapshot, the single source of truth of the BC gate. The generator and
 * `PublicApiSnapshotTest` both use this class, so they cannot measure different things.
 */
final readonly class ApiSnapshotBuilder
{
    /** @var list<string> */
    private array $sourceDirectories;

    /**
     * One root per shipped source tree: every `#[Api]` type the package ships is
     * a promise the gate must watch, wherever it sits.
     */
    public function __construct(string ...$sourceDirectories)
    {
        $this->sourceDirectories = array_values($sourceDirectories);
    }

    /**
     * @return array{api_classes: array<string, array{since: string, stability?: string, methods: list<string>, signatures: array<string, array{params: list<string>, return: string|null, static: bool, inherited_from?: string}>, constants: list<string>}>, internal_classes: list<string>}
     */
    public function build(): array
    {
        $apiClasses = [];
        $internalClasses = [];

        foreach ($this->discoverClasses() as $class) {
            $ref = new ReflectionClass($class);

            $apiAttrs = $ref->getAttributes(Api::class);

            if ($apiAttrs !== []) {
                /** @var Api $apiInstance */
                $apiInstance = $apiAttrs[0]->newInstance();

                $entry = [
                    'since' => $apiInstance->since,
                    'methods' => $this->annotatedMethods($ref),
                    'signatures' => $this->publicSurface($ref),
                    'constants' => $this->annotatedConstants($ref),
                ];

                // Recorded only when it departs from the default, which keeps
                // thousands of identical `"stability": "stable"` lines out of the
                // file while leaving an experimental grade visible at a glance —
                // the "clearly marked in the API snapshot" the deprecation policy
                // promises. BcBreakDetector reads a missing key as stable, which
                // is what the attribute itself defaults to.
                if ($apiInstance->stability !== 'stable') {
                    $entry['stability'] = $apiInstance->stability;
                }

                $apiClasses[$class] = $entry;

                continue;
            }

            if ($ref->getAttributes(Internal::class) !== []) {
                $internalClasses[] = $class;
            }
        }

        ksort($apiClasses);
        sort($internalClasses);

        return [
            'api_classes' => $apiClasses,
            'internal_classes' => $internalClasses,
        ];
    }

    /**
     * Methods this class itself marks `#[Api]`.
     *
     * Declaration-scoped on purpose: this list answers "which members does this
     * class pledge as individually stable", which only its own source can say.
     * An inherited `#[Api]` method is already pledged by the parent that declares
     * it, and reflection would report the parent's attribute here as if this class
     * had written it. The *callable* surface is {@see self::publicSurface()}.
     *
     * @param ReflectionClass<object> $ref
     * @return list<string>
     */
    private function annotatedMethods(ReflectionClass $ref): array
    {
        $methods = [];

        foreach ($ref->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->getDeclaringClass()->getName() !== $ref->getName()) {
                continue;
            }

            if ($method->getAttributes(Api::class) !== []) {
                $methods[] = $method->getName();
            }
        }

        sort($methods);

        return $methods;
    }

    /**
     * Every public method callable on this type, inherited ones included, vendor parents too: a consumer
     * keeps them through a Pulsar `extends`. Methods of PHP's own classes are skipped. A trait's protected
     * members count, since they are copied into the class that uses it.
     *
     * @param ReflectionClass<object> $ref
     * @return array<string, array{params: list<string>, return: string|null, static: bool, inherited_from?: string}>
     */
    private function publicSurface(ReflectionClass $ref): array
    {
        $signatures = [];
        $visibility = $ref->isTrait()
            ? ReflectionMethod::IS_PUBLIC | ReflectionMethod::IS_PROTECTED
            : ReflectionMethod::IS_PUBLIC;

        foreach ($ref->getMethods($visibility) as $method) {
            $declaring = $method->getDeclaringClass();

            if ($declaring->isInternal()) {
                continue;
            }

            $params = [];

            foreach ($method->getParameters() as $param) {
                $paramType = $param->getType();
                $params[] = ($paramType !== null ? ReflectionTypeName::of($paramType) . ' ' : '') . '$' . $param->getName();
            }

            $returnType = $method->getReturnType();

            $signature = [
                'params' => $params,
                'return' => $returnType !== null ? ReflectionTypeName::of($returnType) : null,
                'static' => $method->isStatic(),
            ];

            if ($declaring->getName() !== $ref->getName()) {
                $signature['inherited_from'] = $declaring->getName();
            }

            $signatures[$method->getName()] = $signature;
        }

        ksort($signatures);

        return $signatures;
    }

    /**
     * Constants this class itself marks `#[Api]`.
     *
     * Declaration-scoped for the same reason as {@see self::annotatedMethods()}.
     *
     * @param ReflectionClass<object> $ref
     * @return list<string>
     */
    private function annotatedConstants(ReflectionClass $ref): array
    {
        $constants = [];

        foreach ($ref->getReflectionConstants(ReflectionClassConstant::IS_PUBLIC) as $constant) {
            if ($constant->getDeclaringClass()->getName() !== $ref->getName()) {
                continue;
            }

            if ($constant->getAttributes(Api::class) !== []) {
                $constants[] = $constant->getName();
            }
        }

        sort($constants);

        return $constants;
    }

    /**
     * Discover every class/interface/enum/trait FQCN under the source roots.
     *
     * Traits are in scope: renaming a trait method breaks every consuming class
     * exactly as a removed interface method does.
     *
     * @return list<class-string>
     */
    private function discoverClasses(): array
    {
        $classes = [];

        foreach ($this->sourceDirectories as $directory) {
            if (!is_dir($directory)) {
                continue;
            }

            foreach ($this->phpFilesUnder($directory) as $file) {
                $class = $this->declaredType($file->getPathname());

                if ($class !== null) {
                    $classes[] = $class;
                }
            }
        }

        return $classes;
    }

    /**
     * The type a file declares, or null when it declares none that reflection can open.
     *
     * @return class-string|null
     */
    private function declaredType(string $path): ?string
    {
        $content = file_get_contents($path);

        if ($content === false) {
            return null;
        }

        if (preg_match('/namespace\s+([^;]+);/', $content, $nsMatch) !== 1) {
            return null;
        }

        if (preg_match('/^(?:(?:final|readonly|abstract)\s+)*(?:class|interface|enum|trait)\s+(\w+)/m', $content, $classMatch) !== 1) {
            return null;
        }

        $fqcn = $nsMatch[1] . '\\' . $classMatch[1];

        return self::typeExists($fqcn) ? $fqcn : null;
    }

    /**
     * Every `.php` file beneath a root, outside any `tests` directory.
     *
     * Discovery autoloads each class it names, and a test class is never shipped
     * surface: an extension's `tests/` tree is skipped, not descended into.
     *
     * @return iterable<SplFileInfo>
     */
    private function phpFilesUnder(string $directory): iterable
    {
        $iterator = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS),
            static fn(SplFileInfo $entry): bool => !($entry->isDir() && $entry->getFilename() === 'tests'),
        ));

        foreach ($iterator as $file) {
            if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
                yield $file;
            }
        }
    }

    /**
     * Whether the name resolves to a userland type reflection can open.
     *
     * `class_exists()` alone answers false for a trait. Shared with the test that
     * re-verifies the committed file so the two agree on what an entry may be.
     *
     * @phpstan-assert-if-true class-string $name
     * @psalm-assert-if-true class-string $name
     */
    public static function typeExists(string $name): bool
    {
        return class_exists($name) || interface_exists($name) || enum_exists($name) || trait_exists($name);
    }

    /**
     * What separates two snapshots, by key.
     *
     * API classes compare by name, and one present in both with a different entry
     * is changed; internal classes compare by name, prefixed `internal:`.
     *
     * @param array{api_classes: array<string, mixed>, internal_classes: list<string>} $committed
     * @param array{api_classes: array<string, mixed>, internal_classes: list<string>} $current
     *
     * @return array{added: list<string>, removed: list<string>, changed: list<string>}
     */
    public static function difference(array $committed, array $current): array
    {
        $added = array_keys(array_diff_key($current['api_classes'], $committed['api_classes']));
        $removed = array_keys(array_diff_key($committed['api_classes'], $current['api_classes']));
        $changed = [];

        foreach (array_intersect_key($current['api_classes'], $committed['api_classes']) as $class => $entry) {
            if ($entry !== $committed['api_classes'][$class]) {
                $changed[] = $class;
            }
        }

        foreach (array_diff($current['internal_classes'], $committed['internal_classes']) as $class) {
            $added[] = 'internal:' . $class;
        }

        foreach (array_diff($committed['internal_classes'], $current['internal_classes']) as $class) {
            $removed[] = 'internal:' . $class;
        }

        return ['added' => $added, 'removed' => $removed, 'changed' => $changed];
    }

    /**
     * Count the entries a caller can report after building.
     *
     * @param array{api_classes: array<string, mixed>, internal_classes: list<string>} $snapshot
     * @return array{api: int, internal: int}
     */
    public static function counts(array $snapshot): array
    {
        return [
            'api' => count($snapshot['api_classes']),
            'internal' => count($snapshot['internal_classes']),
        ];
    }
}
