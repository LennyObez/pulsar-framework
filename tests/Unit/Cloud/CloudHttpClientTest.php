<?php

declare(strict_types=1);

namespace Pulsar\Tests\Unit\Cloud;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Pulsar\Cloud\CloudException;
use Pulsar\Cloud\CloudHttpClient;

#[CoversClass(CloudHttpClient::class)]
final class CloudHttpClientTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function incompleteRequests(): iterable
    {
        yield 'no method' => ['', 'https://storage.example.test/bucket'];
        yield 'no URL' => ['GET', ''];
    }

    /**
     * Refused before a handle is opened, so no request leaves for a URL nobody named.
     */
    #[Test]
    #[DataProvider('incompleteRequests')]
    public function itRefusesARequestWithoutAMethodOrAUrl(string $method, string $url): void
    {
        $this->expectException(CloudException::class);
        $this->expectExceptionMessageIsOrContains('a request needs a method and a URL');

        new CloudHttpClient()->request($method, $url);
    }
}
