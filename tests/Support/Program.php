<?php

declare(strict_types=1);

namespace Pulsar\Tests\Support;

use RuntimeException;

use function fwrite;
use function implode;
use function is_resource;
use function proc_close;
use function proc_open;
use function rewind;
use function stream_get_contents;
use function tmpfile;

/**
 * Runs a program to its end and gives back what it said.
 *
 * It writes into files, not into pipes: a pipe holds 4 KB on Windows and 64 KB on Linux, and a program that fills one
 * while the test reads the other waits without end. Its input is its own too: the one of the test is the pipe by which
 * a parallel runner feeds its worker.
 */
final class Program
{
    /**
     * @param list<string> $command
     * @param array<string, string>|null $environment Null for that of the test
     *
     * @return array{int, string, string} The exit code, the output and the errors
     */
    public static function run(
        array $command,
        ?string $folder = null,
        ?array $environment = null,
        string $input = '',
    ): array {
        $files = [self::file($input), self::file(), self::file()];
        $process = proc_open($command, $files, $pipes, $folder, $environment);

        if (!is_resource($process)) {
            throw new RuntimeException('Could not start: ' . implode(' ', $command));
        }

        return [proc_close($process), self::text($files[1]), self::text($files[2])];
    }

    /**
     * @return resource
     */
    private static function file(string $text = '')
    {
        $file = tmpfile();

        if ($file === false) {
            throw new RuntimeException('Could not make a temporary file.');
        }

        fwrite($file, $text);
        rewind($file);

        return $file;
    }

    /**
     * @param resource $file
     */
    private static function text($file): string
    {
        rewind($file);

        return (string) stream_get_contents($file);
    }
}
