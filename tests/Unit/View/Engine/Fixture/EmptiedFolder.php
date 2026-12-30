<?php

declare(strict_types=1);

namespace Pulsar\Tests\Unit\View\Engine\Fixture;

use function array_map;
use function dirname;
use function fclose;
use function feof;
use function fflush;
use function fopen;
use function fread;
use function fstat;
use function fwrite;
use function glob;
use function is_dir;
use function is_file;
use function mkdir;
use function rename;
use function rmdir;
use function stat;
use function str_ends_with;
use function strlen;
use function substr;
use function unlink;

use const GLOB_BRACE;

/**
 * A folder for compiled templates that somebody empties at the worst moments: emptied:///a/real/folder. PHP reads and
 * writes it through this class.
 */
final class EmptiedFolder
{
    public const string SCHEME = 'emptied';

    /** How many times more it is emptied right before a compiled template is run. */
    public static int $beforeRuns = 0;

    /** How many times more it is emptied right before an unfinished file gets its name. */
    public static int $beforeNames = 0;

    /** @var resource|null Given by PHP */
    public $context;

    /** @var resource|null */
    private $handle;

    public function stream_open(string $path, string $mode): bool
    {
        // The cache itself only looks at the date of a compiled template: whoever opens one runs it.
        if ($mode === 'rb' && str_ends_with($path, '.php') && self::$beforeRuns > 0) {
            --self::$beforeRuns;
            self::emptyAround(self::real($path));
        }

        $handle = is_file(self::real($path)) || $mode !== 'rb' ? @fopen(self::real($path), $mode) : false;
        $this->handle = $handle === false ? null : $handle;

        return $handle !== false;
    }

    public function stream_read(int $count): string
    {
        return $this->handle === null || $count < 1 ? '' : (string) fread($this->handle, $count);
    }

    public function stream_write(string $data): int
    {
        return $this->handle === null ? 0 : (int) fwrite($this->handle, $data);
    }

    public function stream_eof(): bool
    {
        return $this->handle === null || feof($this->handle);
    }

    public function stream_flush(): bool
    {
        return $this->handle !== null && fflush($this->handle);
    }

    public function stream_close(): void
    {
        if ($this->handle !== null) {
            fclose($this->handle);
        }
    }

    public function stream_set_option(): bool
    {
        return false;
    }

    /**
     * @return array<int|string, int>|false
     */
    public function stream_stat(): array|false
    {
        return $this->handle === null ? false : fstat($this->handle);
    }

    /**
     * @return array<int|string, int>|false
     */
    public function url_stat(string $path): array|false
    {
        return @stat(self::real($path));
    }

    public function mkdir(string $path, int $mode): bool
    {
        return @mkdir(self::real($path), $mode, true);
    }

    public function unlink(string $path): bool
    {
        return @unlink(self::real($path));
    }

    public function rename(string $from, string $to): bool
    {
        if (self::$beforeNames > 0) {
            --self::$beforeNames;
            self::emptyAround(self::real($from));
        }

        return @rename(self::real($from), self::real($to));
    }

    private static function real(string $path): string
    {
        return substr($path, strlen(self::SCHEME . '://'));
    }

    /**
     * The folder goes too, as when somebody removes the whole cache.
     */
    private static function emptyAround(string $path): void
    {
        $folder = dirname($path);

        if (is_dir($folder)) {
            array_map(unlink(...), glob("$folder/{,.}[!.]*.*", GLOB_BRACE) ?: []);
            @rmdir($folder);
        }
    }
}
