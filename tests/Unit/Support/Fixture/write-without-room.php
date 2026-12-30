<?php

declare(strict_types=1);

// Run by AtomicFileWriterTest in a process that may write only so many bytes in a file: prints what the writer says of
// more than that. Argument: the file to write.

use Pulsar\Support\AtomicFileWriter;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

/** @var array{string, string} $arguments */
$arguments = $_SERVER['argv'] ?? [];

try {
    AtomicFileWriter::write($arguments[1], str_repeat('x', 100_000));
    echo 'written';
} catch (RuntimeException $refusal) {
    echo $refusal->getMessage();
}
