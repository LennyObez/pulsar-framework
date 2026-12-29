<?php

declare(strict_types=1);

namespace Pulsar\AI\Streaming;

use Override;
use Pulsar\AI\Exception\AiStreamException;
use Pulsar\Api\Internal;

use function fopen;
use function http_clear_last_response_headers;
use function http_get_last_response_headers;
use function restore_error_handler;
use function set_error_handler;
use function stream_context_create;

/**
 * Opens a connection with PHP's native http stream wrapper.
 *
 * No curl, no Guzzle — the same constraint {@see \Pulsar\Http\Client\HttpClient}
 * works under.
 */
#[Internal(reason: 'Default opener for the AI streaming transport')]
final readonly class StreamContextOpener implements HttpStreamOpenerInterface
{
    /**
     * @param string $provider Provider name, used only in failure messages
     */
    public function __construct(private string $provider) {}

    #[Override]
    public function open(string $url, array $httpContextOptions): OpenedHttpStream
    {
        $context = stream_context_create(['http' => $httpContextOptions]);

        // The engine keeps the headers of the last request, so a URL that sends none must not find older ones.
        http_clear_last_response_headers();

        // A refused connection emits a PHP warning and returns false. Scope an
        // error handler around the open rather than reaching for `@`, matching
        // HttpHealthCheck; the `=== false` branch below is the failure path.
        set_error_handler(static fn(): bool => true);

        try {
            $handle = fopen($url, 'rb', false, $context);
        } finally {
            restore_error_handler();
        }

        if ($handle === false) {
            throw AiStreamException::transportFailure($this->provider, $url, 'the connection could not be opened');
        }

        return new OpenedHttpStream($handle, http_get_last_response_headers() ?? []);
    }
}
