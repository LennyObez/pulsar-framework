<?php

declare(strict_types=1);

namespace Pulsar\Tests\Unit\Tooling;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Pulsar\Tests\Unit\Tooling\Support\InvokesCiScript;

use function bin2hex;
use function file_get_contents;
use function file_put_contents;
use function is_array;
use function is_file;
use function json_decode;
use function json_encode;
use function random_bytes;
use function realpath;
use function sys_get_temp_dir;
use function unlink;

use const JSON_THROW_ON_ERROR;

/**
 * PHPBench runs from its own dependency tree, without the abandoned annotation package:
 * the planted run turns annotations back on and must fail, so the package is really absent.
 */
#[CoversNothing]
final class BenchToolchainIsolationTest extends TestCase
{
    use InvokesCiScript;

    private const string ROOT = __DIR__ . '/../../..';

    /** @var list<string> */
    private array $written = [];

    protected function tearDown(): void
    {
        foreach ($this->written as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }

        $this->written = [];
    }

    #[Test]
    public function phpbenchIsInstalledOnlyInItsIsolatedTree(): void
    {
        $root = $this->json(self::ROOT . '/composer.json');
        $isolated = $this->json(self::ROOT . '/vendor-bin/phpbench/composer.json');

        self::assertArrayNotHasKey('phpbench/phpbench', $this->section($root, 'require-dev'));
        self::assertArrayNotHasKey('phpbench/phpbench', $this->section($root, 'require'));
        self::assertArrayHasKey('phpbench/phpbench', $this->section($isolated, 'require'));
        self::assertArrayHasKey(
            'doctrine/annotations',
            $this->section($isolated, 'replace'),
            'the isolated tree installs doctrine/annotations again, an abandoned package nothing executes',
        );
    }

    #[Test]
    public function theSharedConfigurationNeverBuildsTheAnnotationReader(): void
    {
        self::assertFalse(
            $this->json(self::ROOT . '/tools/php/phpbench.json')['runner.annotations'] ?? null,
            'tools/php/phpbench.json must set runner.annotations to false: the annotation reader needs a package the isolated tree replaces',
        );

        [$status, $stdout, $stderr] = $this->runScript(self::ROOT . '/vendor/bin/phpbench', '--version', '--config=' . $this->config([]));

        self::assertSame(0, $status, $stdout . $stderr);
    }

    /**
     * The planted defect: annotations on, so the reader is built and the replaced package is missing.
     */
    #[Test]
    public function turningAnnotationsBackOnFailsBecauseThePackageIsAbsent(): void
    {
        [$status, $stdout, $stderr] = $this->runScript(
            self::ROOT . '/vendor/bin/phpbench',
            '--version',
            '--config=' . $this->config(['runner.annotations' => true]),
        );

        self::assertNotSame(0, $status, 'PHPBench built its annotation reader, so doctrine/annotations is still installed: ' . $stdout);
        self::assertStringContainsString('Doctrine', $stdout . $stderr);
    }

    /**
     * The shared configuration with overrides, written beside nothing it could disturb.
     *
     * @param array<string, mixed> $overrides
     */
    private function config(array $overrides): string
    {
        $config = $this->json(self::ROOT . '/tools/php/phpbench.json');
        $bootstrap = realpath(self::ROOT . '/tools/php/bootstrap.php');

        self::assertIsString($bootstrap);

        $config['runner.bootstrap'] = $bootstrap;
        unset($config['runner.path']);

        $path = sys_get_temp_dir() . '/pulsar-phpbench-isolation-' . bin2hex(random_bytes(6)) . '.json';
        $this->written[] = $path;
        file_put_contents($path, json_encode([...$config, ...$overrides], JSON_THROW_ON_ERROR));

        return $path;
    }

    /**
     * @return array<string, mixed>
     */
    private function json(string $path): array
    {
        /** @var mixed $decoded */
        $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @param array<string, mixed> $manifest
     *
     * @return array<string, mixed>
     */
    private function section(array $manifest, string $key): array
    {
        $section = $manifest[$key] ?? [];

        self::assertTrue(is_array($section), $key . ' is not an object');

        /** @var array<string, mixed> $section */
        return $section;
    }
}
