<?php

declare(strict_types=1);

namespace Pulsar\Tests\Unit\Tooling\Support;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversMethod;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use RuntimeException;
use SimpleXMLElement;
use SplFileInfo;

use function array_keys;
use function class_exists;
use function dirname;
use function enum_exists;
use function file_get_contents;
use function interface_exists;
use function is_dir;
use function preg_match;
use function realpath;
use function sprintf;
use function str_ends_with;
use function str_starts_with;
use function trait_exists;

use const DIRECTORY_SEPARATOR;

/**
 * The coverage targets PHPUnit's coverage run would reject: php-code-coverage maps only
 * a class or enum declared under the configuration's `<source>`.
 */
final readonly class CoverageTargets
{
    /** @var list<string> */
    private array $sourceDirectories;

    public function __construct(string $phpunitXml)
    {
        $xml = new SimpleXMLElement((string) file_get_contents($phpunitXml));
        $directories = [];

        foreach ($xml->source->include->directory ?? [] as $directory) {
            $resolved = realpath(dirname($phpunitXml) . DIRECTORY_SEPARATOR . (string) $directory);

            if ($resolved === false || !is_dir($resolved)) {
                throw new RuntimeException(sprintf('<source> names %s, which is not a directory', (string) $directory));
            }

            $directories[] = $resolved . DIRECTORY_SEPARATOR;
        }

        if ($directories === []) {
            throw new RuntimeException('phpunit.xml declares no <source> directory');
        }

        $this->sourceDirectories = $directories;
    }

    /**
     * Every test class in the configuration's test suites.
     *
     * @return list<class-string>
     */
    public static function testClasses(string $phpunitXml): array
    {
        $xml = new SimpleXMLElement((string) file_get_contents($phpunitXml));
        $classes = [];

        foreach ($xml->testsuites->testsuite ?? [] as $suite) {
            foreach ($suite->directory as $directory) {
                foreach (self::testFilesUnder(dirname($phpunitXml), (string) $directory) as $path) {
                    $class = self::testClassIn($path);

                    if ($class !== null) {
                        $classes[$class] = true;
                    }
                }
            }
        }

        if ($classes === []) {
            throw new RuntimeException('no test class found in the configured test suites');
        }

        return array_keys($classes);
    }

    /**
     * @return iterable<string>
     */
    private static function testFilesUnder(string $configurationDirectory, string $directory): iterable
    {
        $root = realpath($configurationDirectory . DIRECTORY_SEPARATOR . $directory);

        if ($root === false) {
            throw new RuntimeException(sprintf('test suite directory %s does not exist', $directory));
        }

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof SplFileInfo && str_ends_with($file->getFilename(), 'Test.php')) {
                yield $file->getPathname();
            }
        }
    }

    /**
     * The class a test file declares, loaded, or null when it declares none.
     *
     * @return class-string|null
     */
    private static function testClassIn(string $path): ?string
    {
        $source = (string) file_get_contents($path);

        if (
            preg_match('/^namespace\s+([^;]+);/m', $source, $namespace) !== 1
            || preg_match('/^(?:final\s+|abstract\s+|readonly\s+)*class\s+(\w+)/m', $source, $class) !== 1
        ) {
            return null;
        }

        $name = $namespace[1] . '\\' . $class[1];

        // PHPUnit loads test files by path; not every suite is autoloadable.
        if (!class_exists($name)) {
            require_once $path;
        }

        if (!class_exists($name)) {
            throw new RuntimeException(sprintf('%s does not declare %s', $path, $name));
        }

        return $name;
    }

    /**
     * Why each of the test class's coverage targets would be rejected.
     *
     * @param class-string $testClass
     *
     * @return list<string>
     */
    public function rejectedTargetsOf(string $testClass): array
    {
        $rejected = [];
        $test = new ReflectionClass($testClass);

        foreach ($test->getAttributes(CoversClass::class) as $attribute) {
            $reason = $this->rejection($attribute->newInstance()->className());

            if ($reason !== null) {
                $rejected[] = $testClass . ' covers ' . $reason;
            }
        }

        foreach ($test->getAttributes(CoversMethod::class) as $attribute) {
            $reason = $this->rejection($attribute->newInstance()->className());

            if ($reason !== null) {
                $rejected[] = $testClass . ' covers a method of ' . $reason;
            }
        }

        return $rejected;
    }

    private function rejection(string $target): ?string
    {
        if (interface_exists($target)) {
            return $target . ', an interface: it holds no executable line';
        }

        if (trait_exists($target)) {
            return $target . ', a trait: #[CoversTrait] is the attribute for it';
        }

        if (!class_exists($target) && !enum_exists($target)) {
            return $target . ', which does not exist';
        }

        $declared = new ReflectionClass($target)->getFileName();
        $file = $declared === false ? false : realpath($declared);

        if ($file === false) {
            return $target . ', which is built into PHP';
        }

        foreach ($this->sourceDirectories as $directory) {
            if (str_starts_with($file, $directory)) {
                return null;
            }
        }

        return $target . ', declared outside every <source> directory in ' . $file;
    }
}
