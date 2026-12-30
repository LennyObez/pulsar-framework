<?php

declare(strict_types=1);

namespace Pulsar\Tests\Unit\Support;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Pulsar\Support\AtomicFileWriter;
use RuntimeException;

use function file_get_contents;
use function filesize;
use function hash;
use function hash_file;
use function is_dir;
use function mkdir;
use function proc_close;
use function proc_open;
use function rmdir;
use function scandir;
use function stream_get_contents;
use function sys_get_temp_dir;
use function unlink;

use const PHP_BINARY;

#[CoversClass(AtomicFileWriter::class)]
final class AtomicFileWriterTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pulsar_atomic_' . bin2hex(random_bytes(4));
        mkdir($this->tempDir, 0o755, true);
    }

    protected function tearDown(): void
    {
        // Clean up any files created during tests
        $files = glob($this->tempDir . DIRECTORY_SEPARATOR . '*');

        if ($files !== false) {
            foreach ($files as $file) {
                @unlink($file);
            }
        }

        if (is_dir($this->tempDir)) {
            @rmdir($this->tempDir);
        }
    }

    #[Test]
    public function it_writes_content_to_new_file(): void
    {
        $path = $this->tempDir . DIRECTORY_SEPARATOR . 'test.txt';

        AtomicFileWriter::write($path, 'hello world');

        self::assertFileExists($path);
        self::assertSame('hello world', file_get_contents($path));
    }

    #[Test]
    public function it_overwrites_existing_file(): void
    {
        $path = $this->tempDir . DIRECTORY_SEPARATOR . 'test.txt';

        AtomicFileWriter::write($path, 'first');
        AtomicFileWriter::write($path, 'second');

        self::assertSame('second', file_get_contents($path));
    }

    #[Test]
    public function it_writes_empty_content(): void
    {
        $path = $this->tempDir . DIRECTORY_SEPARATOR . 'empty.txt';

        AtomicFileWriter::write($path, '');

        self::assertFileExists($path);
        self::assertSame('', file_get_contents($path));
    }

    #[Test]
    public function it_throws_when_parent_directory_missing(): void
    {
        $path = $this->tempDir . DIRECTORY_SEPARATOR . 'nonexistent' . DIRECTORY_SEPARATOR . 'file.txt';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Failed to write temporary file');

        AtomicFileWriter::write($path, 'content');
    }

    #[Test]
    public function it_leaves_no_temp_files_on_successful_write(): void
    {
        $path = $this->tempDir . DIRECTORY_SEPARATOR . 'clean.txt';

        AtomicFileWriter::write($path, 'content');

        $files = glob($this->tempDir . DIRECTORY_SEPARATOR . '.tmp.*');
        self::assertSame([], $files ?: []);
    }

    /**
     * Whoever comes to a full disk tries again and again: nothing may pile up there, and what was written before stays.
     */
    #[Test]
    #[RequiresOperatingSystemFamily('Linux')]
    #[TestWith(['0'])]
    #[TestWith(['8'])]
    public function a_disk_without_room_keeps_what_it_had_and_nothing_else(string $blocks): void
    {
        $path = "$this->tempDir/page.php";
        AtomicFileWriter::write($path, 'the page of yesterday');
        $process = proc_open(
            ['sh', '-c', 'trap "" XFSZ; ulimit -f ' . $blocks . '; exec "$0" "$@"', PHP_BINARY, __DIR__ . '/Fixture/write-without-room.php', $path],
            [1 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $said = (string) stream_get_contents($pipes[1]);
        proc_close($process);

        self::assertStringStartsWith('Failed to write temporary file', $said);
        self::assertSame('the page of yesterday', file_get_contents($path));
        self::assertSame(['.', '..', 'page.php'], scandir($this->tempDir));
    }

    #[Test]
    public function it_handles_binary_content(): void
    {
        $path = $this->tempDir . DIRECTORY_SEPARATOR . 'binary.bin';
        $binary = random_bytes(256);

        AtomicFileWriter::write($path, $binary);

        self::assertSame($binary, file_get_contents($path));
    }

    #[Test]
    public function it_handles_large_content(): void
    {
        $path = $this->tempDir . DIRECTORY_SEPARATOR . 'large.txt';
        $size = 1024 * 1024; // 1 MB
        $content = str_repeat('x', $size);

        AtomicFileWriter::write($path, $content);

        // Compare via hash to avoid holding two 1 MB copies in memory
        // (the full suite accumulates ~120 MB before reaching this test).
        $expectedHash = hash('sha256', $content);
        unset($content);

        self::assertSame($size, filesize($path));
        self::assertSame($expectedHash, hash_file('sha256', $path));
    }
}
