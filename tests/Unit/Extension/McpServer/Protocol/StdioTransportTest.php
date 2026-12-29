<?php

declare(strict_types=1);

namespace Pulsar\Tests\Unit\Extension\McpServer\Protocol;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Pulsar\Extension\McpServer\Exception\McpException;
use Pulsar\Extension\McpServer\Internal\Protocol\StdioTransport;

use function fopen;
use function str_repeat;
use function stream_get_contents;

#[CoversClass(StdioTransport::class)]
final class StdioTransportTest extends TestCase
{
    #[Test]
    public function maxMessageSizeConstant(): void
    {
        self::assertSame(2_097_152, StdioTransport::MAX_MESSAGE_SIZE);
    }

    #[Test]
    public function writeLineRejectsOversizedData(): void
    {
        $transport = new StdioTransport();
        $oversized = str_repeat('x', StdioTransport::MAX_MESSAGE_SIZE + 1);

        $this->expectException(McpException::class);
        $this->expectExceptionMessageIsOrContains('Response exceeds maximum size');

        $transport->writeLine($oversized);
    }

    #[Test]
    public function writeLineDoesNotThrowForDataWithinLimit(): void
    {
        $output = fopen('php://memory', 'w+');
        self::assertIsResource($output);

        new StdioTransport(output: $output)->writeLine('{"jsonrpc":"2.0","result":{}}');

        self::assertSame('{"jsonrpc":"2.0","result":{}}', stream_get_contents($output, offset: 0));
    }

    #[Test]
    public function writeLineRejectsDataExceedingLimitByOne(): void
    {
        $transport = new StdioTransport();
        $data = str_repeat('a', StdioTransport::MAX_MESSAGE_SIZE + 1);

        $this->expectException(McpException::class);

        $transport->writeLine($data);
    }

    #[Test]
    public function writeErrorEndsTheLine(): void
    {
        $errors = fopen('php://memory', 'w+');
        self::assertIsResource($errors);

        new StdioTransport(errors: $errors)->writeError('diagnostic message');

        self::assertSame("diagnostic message\n", stream_get_contents($errors, offset: 0));
    }
}
