<?php

declare(strict_types=1);

namespace Pulsar\Extension\McpServer\Tests\Unit\Internal\Protocol;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Pulsar\Extension\McpServer\Exception\McpException;
use Pulsar\Extension\McpServer\Internal\Protocol\StdioTransport;

use function fopen;
use function fwrite;
use function rewind;
use function str_repeat;
use function stream_get_contents;

/**
 * The streams are in memory: what is written to those of the process ends in the log of the run.
 */
#[CoversClass(StdioTransport::class)]
final class StdioTransportTest extends TestCase
{
    #[Test]
    public function maxMessageSizeIsDefinedAt2MB(): void
    {
        self::assertSame(2_097_152, StdioTransport::MAX_MESSAGE_SIZE);
    }

    #[Test]
    public function writeLineRejectsOversizedMessages(): void
    {
        $output = self::stream();

        try {
            new StdioTransport(output: $output)->writeLine(str_repeat('A', StdioTransport::MAX_MESSAGE_SIZE + 1));
            self::fail('A message of any size is written');
        } catch (McpException $refusal) {
            self::assertStringContainsString('exceeds maximum size', $refusal->getMessage());
        }

        self::assertSame('', self::contentsOf($output));
    }

    #[Test]
    public function writeLineAcceptsExactMaxSizeMessage(): void
    {
        $output = self::stream();
        $exact = str_repeat('A', StdioTransport::MAX_MESSAGE_SIZE);
        new StdioTransport(output: $output)->writeLine($exact);

        self::assertTrue(self::contentsOf($output) === $exact, 'Another message was written than the one that was given');
    }

    #[Test]
    public function writeLineAddsNothing(): void
    {
        $output = self::stream();
        $transport = new StdioTransport(output: $output);
        $transport->writeLine('');
        $transport->writeLine("{}\n");

        self::assertSame("{}\n", self::contentsOf($output));
    }

    #[Test]
    public function writeErrorWritesOneLineBesideTheMessages(): void
    {
        [$output, $errors] = [self::stream(), self::stream()];
        new StdioTransport(output: $output, errors: $errors)->writeError('diagnostic message');

        self::assertSame("diagnostic message\n", self::contentsOf($errors));
        self::assertSame('', self::contentsOf($output));
    }

    #[Test]
    public function readLineReadsOneMessageAtATimeUntilTheEnd(): void
    {
        $transport = new StdioTransport(self::stream("{\"id\":1}\r\n\n{\"id\":2}"));

        self::assertSame(['{"id":1}', '', '{"id":2}', null], [$transport->readLine(), $transport->readLine(), $transport->readLine(), $transport->readLine()]);
    }

    #[Test]
    public function readLineRejectsOversizedMessages(): void
    {
        $transport = new StdioTransport(self::stream(str_repeat('A', StdioTransport::MAX_MESSAGE_SIZE + 1) . "\n"));

        $this->expectException(McpException::class);
        $this->expectExceptionMessageIsOrContains('exceeds maximum size');
        $transport->readLine();
    }

    /**
     * @return resource
     */
    private static function stream(string $contents = '')
    {
        $stream = fopen('php://memory', 'w+');
        self::assertIsResource($stream);
        fwrite($stream, $contents);
        rewind($stream);

        return $stream;
    }

    /**
     * @param resource $stream
     */
    private static function contentsOf($stream): string
    {
        rewind($stream);

        return (string) stream_get_contents($stream);
    }
}
