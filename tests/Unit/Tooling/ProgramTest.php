<?php

declare(strict_types=1);

namespace Pulsar\Tests\Unit\Tooling;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Pulsar\Tests\Support\Program;
use Pulsar\Tests\Unit\Documentation\Support\TrackedFiles;

use function dirname;
use function file_get_contents;
use function getenv;
use function preg_match;
use function realpath;
use function str_repeat;
use function sys_get_temp_dir;

use const PHP_BINARY;

/**
 * The runner that every test of a program goes through.
 */
#[CoversNothing]
final class ProgramTest extends TestCase
{
    /**
     * Both outputs are larger than any pipe holds.
     */
    #[Test]
    public function itGivesBackAllThatAProgramSays(): void
    {
        $code = 'fwrite(STDERR, str_repeat("e", 300_000)); echo str_repeat("o", 300_000), stream_get_contents(STDIN), '
            . '" in ", realpath(getcwd()), " with ", getenv("GIVEN"); exit(7);';

        [$status, $output, $errors] = Program::run(
            [PHP_BINARY, '-r', $code],
            sys_get_temp_dir(),
            [...getenv(), 'GIVEN' => 'a variable'],
            ' typed',
        );

        self::assertSame(7, $status);
        self::assertSame(str_repeat('o', 300_000) . ' typed in ' . realpath(sys_get_temp_dir()) . ' with a variable', $output);
        self::assertSame(str_repeat('e', 300_000), $errors);
    }

    #[Test]
    public function aProgramThatReadsItsInputFindsItEmpty(): void
    {
        self::assertSame([0, 'end', ''], Program::run([PHP_BINARY, '-r', 'echo stream_get_contents(STDIN), "end";']));
    }

    /**
     * A test that reads the two outputs of a program from two pipes hangs as soon as the program fills the second.
     */
    #[Test]
    public function noTestReadsTheOutputsOfAProgramFromTwoPipes(): void
    {
        $root = dirname(__DIR__, 3);
        $found = [];

        foreach (TrackedFiles::under($root, '.php', 'tests', 'extensions/*/tests') as $path) {
            if (preg_match('/1 => \[\s*\'pipe\',\s*\'w\'\s*\],\s*2 => \[\s*\'pipe\'/', (string) file_get_contents("{$root}/{$path}")) === 1) {
                $found[] = $path;
            }
        }

        self::assertSame([], $found, 'Run the program with ' . Program::class . '.');
    }
}
