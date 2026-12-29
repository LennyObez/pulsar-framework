<?php

declare(strict_types=1);

/**
 * Authenticated request with audit, in a fresh PHP process: prints its peak allocation in bytes above
 * the loaded autoloader, which in a test install includes tooling that production never ships.
 */

require __DIR__ . '/../../../vendor/autoload.php';

memory_reset_peak_usage();
$baseline = memory_get_usage();

use Pulsar\Http\Message\ServerRequest;
use Pulsar\Tests\Benchmark\Support\BenchmarkPipelineFactory;

$factory = new BenchmarkPipelineFactory();
$pipeline = $factory->createPipeline('request.with_audit');
$handler = $factory->createHandler();

$request = new ServerRequest(method: 'GET', uri: '/bench/api/resource');
$request = $request->withHeader('Accept', 'application/json');

$response = $pipeline->process($request, $handler);

echo memory_get_peak_usage() - $baseline;
