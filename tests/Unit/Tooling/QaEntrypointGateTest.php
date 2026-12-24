<?php

declare(strict_types=1);

namespace Pulsar\Tests\Unit\Tooling;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Pulsar\Tests\Support\Gates\GuardsGate;
use Pulsar\Tests\Unit\Tooling\Support\InvokesShellGate;
use Pulsar\Tests\Unit\Tooling\Support\TemporaryTree;

use function chmod;
use function file_get_contents;
use function getenv;
use function is_string;
use function mkdir;

use const DIRECTORY_SEPARATOR;
use const PATH_SEPARATOR;

/**
 * Guards scripts/qa, the local entrypoint CONTRIBUTING.md names, against a copy run
 * with `composer` and `pnpm` stubbed on PATH, so the script's own verdict is observed.
 */
#[CoversNothing]
#[GuardsGate(gate: 'scripts/qa', plants: 'a checkout without node_modules, and a pnpm gate that fails, each of which must fail the run')]
final class QaEntrypointGateTest extends TestCase
{
    use InvokesShellGate;

    private const string SCRIPT = __DIR__ . '/../../../scripts/qa';

    private ?TemporaryTree $tree = null;

    protected function tearDown(): void
    {
        $this->tree?->remove();
        $this->tree = null;
    }

    #[Test]
    public function itFailsWhenTheJavaScriptToolchainIsMissing(): void
    {
        [$status, $stdout] = $this->runQa(withNodeModules: false, failingPnpmTarget: null);

        self::assertSame(
            1,
            $status,
            'scripts/qa passed a checkout with no node_modules, so a local run reports every check '
            . 'passed while the JavaScript half was never checked.' . $stdout,
        );
        self::assertStringContainsString('[FAIL] JS/TS: node_modules not found', $stdout);
    }

    #[Test]
    public function itFailsWhenAPnpmGateFails(): void
    {
        [$status, $stdout] = $this->runQa(withNodeModules: true, failingPnpmTarget: 'typecheck');

        self::assertSame(1, $status, 'scripts/qa passed although pnpm typecheck failed.' . $stdout);
        self::assertStringContainsString('[FAIL] pnpm typecheck', $stdout);
    }

    /**
     * The control: every gate passing is a pass, so the refusals above are about their defects.
     */
    #[Test]
    public function itPassesWhenEveryGatePasses(): void
    {
        [$status, $stdout] = $this->runQa(withNodeModules: true, failingPnpmTarget: null);

        self::assertSame(0, $status, $stdout);
        self::assertStringContainsString('All checks passed.', $stdout);
    }

    /**
     * @return array{0: int, 1: string, 2: string} exit code, stdout, stderr
     */
    private function runQa(bool $withNodeModules, ?string $failingPnpmTarget): array
    {
        $bash = $this->bashBinary();

        if ($bash === null) {
            self::markTestSkipped('No POSIX shell found (set PULSAR_BASH to one); scripts/qa is a bash script.');
        }

        $tree = TemporaryTree::create('qa');
        $this->tree = $tree;

        $tree->write('scripts/qa', (string) file_get_contents(self::SCRIPT));
        $tree->write('stubs/composer', "#!/usr/bin/env bash\necho \"composer \$*\"\nexit 0\n");
        $tree->write(
            'stubs/pnpm',
            "#!/usr/bin/env bash\necho \"pnpm \$*\"\n"
            . ($failingPnpmTarget === null ? '' : "[ \"\$1\" = '" . $failingPnpmTarget . "' ] && exit 1\n")
            . "exit 0\n",
        );
        chmod($tree->path . '/stubs/composer', 0o700);
        chmod($tree->path . '/stubs/pnpm', 0o700);

        if ($withNodeModules) {
            mkdir($tree->path . DIRECTORY_SEPARATOR . 'node_modules');
        }

        $path = getenv('PATH');

        return $this->runShellGate(
            $bash,
            $tree->path . '/scripts/qa',
            $tree->path,
            ['PATH' => $tree->path . DIRECTORY_SEPARATOR . 'stubs' . PATH_SEPARATOR . (is_string($path) ? $path : '')],
        );
    }
}
