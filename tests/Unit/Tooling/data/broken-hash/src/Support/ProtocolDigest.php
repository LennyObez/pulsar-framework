<?php

declare(strict_types=1);

namespace Pulsar\Tests\Unit\Tooling\Data\BrokenHash\Support;

function digestThatAProtocolLaysDown(string $data): string
{
    return sha1($data, true);
}
