<?php

declare(strict_types=1);

namespace Pulsar\Tests\Unit\Documentation;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function array_any;
use function class_exists;
use function count;
use function dirname;
use function file_get_contents;
use function glob;
use function implode;
use function in_array;
use function interface_exists;
use function is_array;
use function is_string;
use function json_decode;
use function preg_match;
use function preg_match_all;
use function sprintf;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function strpos;
use function substr;

use const JSON_THROW_ON_ERROR;
use const PREG_OFFSET_CAPTURE;

/**
 * Each package a bundled manifest `"replaces"` that rc.11 shipped must share a `###`
 * heading of the upgrade guide's rc.11 to rc.12 chapter with its replacement; the BC
 * gate cannot see these moves, the rc.11 snapshot held `src/` only.
 */
#[CoversNothing]
final class UpgradeGuideReplacementsTest extends TestCase
{
    /**
     * The extensions 1.0.0-rc.11 shipped, from the release commit:
     * `git ls-tree -d --name-only 2c9cd9e5d extensions/`, each manifest's `name`.
     */
    private const array RC11_PACKAGES = [
        'pulsar/admin', 'pulsar/analytics', 'pulsar/cms', 'pulsar/example', 'pulsar/form',
        'pulsar/forum', 'pulsar/graphql', 'pulsar/mcp-server', 'pulsar/oauth2',
        'pulsar/observability-export', 'pulsar/opentelemetry', 'pulsar/orm', 'pulsar/payments',
        'pulsar/psr7-bridge', 'pulsar/social-sso', 'pulsar/studio', 'pulsar/webauthn',
    ];

    private const string CHAPTER = '## Upgrading from 1.0.0-rc.11 to 1.0.0-rc.12';

    #[Test]
    public function everyReplacedRc11ExtensionIsDocumentedWithItsReplacement(): void
    {
        [$missing, $skipped] = self::unrecorded($this->guide(), $this->replacements());

        self::assertSame([], $missing, sprintf(
            "The upgrade guide's rc.11 to rc.12 chapter has no heading naming these replacements:\n  %s\n"
            . 'Not required, because rc.11 never shipped them: %s',
            implode("\n  ", $missing),
            $skipped === [] ? 'none' : implode(', ', $skipped),
        ));
    }

    #[Test]
    public function aReplacementTheGuideStopsNamingIsReported(): void
    {
        $guide = str_replace(' and `pulsar/webauthn` are replaced', ' are replaced', $this->guide(), $count);
        self::assertSame(1, $count, 'the heading this case edits was reworded; update the planted edit');

        self::assertContains('pulsar/webauthn -> pulsar/auth', self::unrecorded($guide, $this->replacements())[0]);
    }

    #[Test]
    public function aDeprecationWithoutItsSectionIsReported(): void
    {
        $guide = $this->guide();
        $heading = '### `pulsar/opentelemetry`';
        $guide = substr($guide, 0, (int) strpos($guide, $heading)) . substr($guide, (int) strpos($guide, '## Breaking changes summary'));

        self::assertContains('pulsar/opentelemetry -> pulsar/observability', self::unrecorded($guide, $this->replacements())[0]);
    }

    #[Test]
    public function aNewReplacementOfAnRc11ExtensionIsReported(): void
    {
        $replacements = $this->replacements();
        $replacements['pulsar/payments'][] = 'pulsar/form';

        self::assertContains('pulsar/form -> pulsar/payments', self::unrecorded($this->guide(), $replacements)[0]);
    }

    /**
     * @param array<string, list<string>> $replacements replacing package => packages it replaces
     *
     * @return array{list<string>, list<string>} the undocumented pairs, and the replaced
     *     packages skipped because rc.11 never shipped them
     */
    private static function unrecorded(string $guide, array $replacements): array
    {
        $headings = self::chapterHeadings($guide);
        $missing = [];
        $skipped = [];

        foreach ($replacements as $replacing => $replaced) {
            foreach ($replaced as $package) {
                if (!in_array($package, self::RC11_PACKAGES, true)) {
                    $skipped[] = $package;
                } elseif (!array_any(
                    $headings,
                    static fn(string $heading): bool => str_contains($heading, '`' . $package . '`') && str_contains($heading, '`' . $replacing . '`'),
                )) {
                    $missing[] = $package . ' -> ' . $replacing;
                }
            }
        }

        return [$missing, $skipped];
    }

    /**
     * The `###` headings of the rc.11 to rc.12 chapter.
     *
     * @return list<string>
     */
    private static function chapterHeadings(string $guide): array
    {
        $start = strpos($guide, self::CHAPTER);
        self::assertNotFalse($start, 'the upgrade guide has no rc.11 to rc.12 chapter; its heading changed under this test');

        $chapter = substr($guide, $start + 1);
        $end = preg_match('/^## /m', $chapter, $match, PREG_OFFSET_CAPTURE) === 1 ? $match[0][1] : null;
        preg_match_all('/^### (.+)$/m', $end === null ? $chapter : substr($chapter, 0, $end), $headings);

        return $headings[1];
    }

    /**
     * @return list<string>
     */
    private static function manifests(): array
    {
        $extensions = dirname(__DIR__, 3) . '/extensions';

        return [...(glob($extensions . '/*/pulsar.json') ?: []), ...(glob($extensions . '/*/*/pulsar.json') ?: [])];
    }

    /**
     * @return array<string, list<string>>
     */
    private function replacements(): array
    {
        $replacements = [];

        foreach (self::manifests() as $manifest) {
            $data = json_decode((string) file_get_contents($manifest), true, 32, JSON_THROW_ON_ERROR);

            if (!is_array($data) || !is_string($data['name'] ?? null) || !is_array($data['replaces'] ?? null)) {
                continue;
            }

            foreach ($data['replaces'] as $package) {
                self::assertIsString($package, $manifest . ' lists a non-string in "replaces"');
                $replacements[$data['name']][] = $package;
            }
        }

        self::assertNotSame([], $replacements, 'no bundled manifest declares "replaces"; the manifest format changed under this test');

        return $replacements;
    }

    /**
     * A migration table that names a class the replacement does not ship sends an
     * import to a class that fails to autoload.
     */
    #[Test]
    public function everyReplacementClassTheGuideNamesExists(): void
    {
        $guide = $this->guide();
        $start = (int) strpos($guide, self::CHAPTER);
        $chapter = substr($guide, $start, (int) strpos($guide, "\n## ", $start + 1) - $start);
        preg_match_all('/^\|[^|\n]*\|\s*`([A-Z][A-Za-z0-9]*(?:\\\\[A-Z][A-Za-z0-9]*)+)`\s*\|$/m', $chapter, $rows);

        $missing = [];

        foreach ($rows[1] as $name) {
            $class = str_starts_with($name, 'Pulsar\\') ? $name : 'Pulsar\\Extension\\' . $name;

            if (!class_exists($class) && !interface_exists($class)) {
                $missing[] = $class;
            }
        }

        self::assertGreaterThan(5, count($rows[1]), 'the migration tables name no class any more; their format changed under this test');
        self::assertSame([], $missing, 'the upgrade guide maps imports to classes that do not exist');
    }

    private function guide(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/docs/upgrade.md');
    }
}
