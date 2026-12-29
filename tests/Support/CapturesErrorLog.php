<?php

declare(strict_types=1);

namespace Pulsar\Tests\Support;

use function bin2hex;
use function file_get_contents;
use function ini_get;
use function ini_set;
use function is_file;
use function random_bytes;
use function sys_get_temp_dir;
use function unlink;

/**
 * Captures what an action writes through `error_log()`, redirected to a file while it runs: the CLI
 * writes it to stderr, which no output buffer sees, and PHPUnit's `expectErrorLog()` asserts presence,
 * not content.
 */
trait CapturesErrorLog
{
    /**
     * @param callable(): void $action
     *
     * @return string Everything the action wrote through error_log(), date prefixes included
     */
    private function errorLogWritten(callable $action): string
    {
        $previous = (string) ini_get('error_log');
        $sink = sys_get_temp_dir() . '/pulsar-error-log-' . bin2hex(random_bytes(6)) . '.log';
        ini_set('error_log', $sink);

        try {
            $action();
        } finally {
            ini_set('error_log', $previous);
            $written = is_file($sink) ? (string) file_get_contents($sink) : '';
            @unlink($sink);
        }

        return $written;
    }
}
