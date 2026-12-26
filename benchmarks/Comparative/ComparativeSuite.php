<?php

declare(strict_types=1);

namespace Pulsar\Benchmark\Comparative;

use Pulsar\Http\Message\Response;
use Pulsar\Http\Method;
use Pulsar\Routing\Route;
use Pulsar\Routing\RouteCompiler;
use Pulsar\Routing\Router;
use Throwable;

use function array_sum;
use function hrtime;
use function round;
use function sort;

/**
 * The comparative suite benchmark-regression.yml runs against both sides of a pull request:
 * side-effect free, so the pull request's copy runs against the merge base's code, and a
 * benchmark the code cannot run is reported, never measured as zero.
 */
final class ComparativeSuite
{
    /** @var array<string, array{ops_per_sec: float, avg_ns: float, p50_ns: float, p95_ns: float, p99_ns: float}> */
    private array $results = [];

    /** @var array<string, string> */
    private array $unavailable = [];

    public function __construct(
        private readonly int $iterations = 10_000,
        private readonly int $warmup = 100,
    ) {}

    /**
     * @return array{
     *     results: array<string, array{ops_per_sec: float, avg_ns: float, p50_ns: float, p95_ns: float, p99_ns: float}>,
     *     unavailable: array<string, string>
     * }
     */
    public function measure(): array
    {
        $this->results = [];
        $this->unavailable = [];

        $this->attempt(['hello_world'], $this->benchHelloWorld(...));
        $this->attempt(['json_response'], $this->benchJsonResponse(...));
        $this->attempt(['static_route_match'], $this->benchStaticRouteMatch(...));
        $this->attempt(['dynamic_route_match'], $this->benchDynamicRouteMatch(...));
        $this->attempt(['compiled_static_match', 'compiled_dynamic_match'], $this->benchCompiledRouteMatch(...));
        $this->attempt(['route_compilation'], $this->benchRouteCompilation(...));

        return ['results' => $this->results, 'unavailable' => $this->unavailable];
    }

    /**
     * @param list<string> $names the benchmarks the group records
     * @param callable(): void $group
     */
    private function attempt(array $names, callable $group): void
    {
        try {
            $group();
        } catch (Throwable $failure) {
            foreach ($names as $name) {
                unset($this->results[$name]);
                $this->unavailable[$name] = $failure::class . ': ' . $failure->getMessage();
            }
        }
    }

    private function benchHelloWorld(): void
    {
        $this->benchmark('hello_world', static function (): void {
            $response = new Response(statusCode: 200, body: 'Hello, World!');
            $_ = (string) $response->getBody();
        });
    }

    private function benchJsonResponse(): void
    {
        $data = [
            'id' => 1,
            'name' => 'Benchmark User',
            'email' => 'bench@pulsar.dev',
            'roles' => ['admin', 'editor'],
            'metadata' => ['last_login' => '2026-01-01T00:00:00Z'],
        ];

        $this->benchmark('json_response', static function () use ($data): void {
            $_ = (string) Response::json($data)->getBody();
        });
    }

    private function benchStaticRouteMatch(): void
    {
        $router = new Router();

        for ($i = 0; $i < 100; $i++) {
            $router->get("/api/v1/resource-{$i}", 'Controller::index', "resource.{$i}");
        }

        $router->get('/api/v1/target', 'Controller::target', 'target');

        $this->benchmark('static_route_match', static function () use ($router): void {
            $router->match(Method::GET, '/api/v1/target');
        });
    }

    private function benchDynamicRouteMatch(): void
    {
        $router = new Router();

        for ($i = 0; $i < 50; $i++) {
            $router->get("/api/v1/resource-{$i}/{id}", 'Controller::show');
        }

        $router->get('/api/v1/users/{id}', 'Controller::showUser', 'user.show');

        $this->benchmark('dynamic_route_match', static function () use ($router): void {
            $router->match(Method::GET, '/api/v1/users/42');
        });
    }

    private function benchCompiledRouteMatch(): void
    {
        $router = new Router();

        for ($i = 0; $i < 50; $i++) {
            $router->get("/api/v1/static-{$i}", 'Controller::index');
        }

        for ($i = 0; $i < 50; $i++) {
            $router->get("/api/v1/dynamic-{$i}/{id}", 'Controller::show');
        }

        $router->get('/api/v1/users/{id}', 'Controller::showUser', 'user.show');

        $tree = new RouteCompiler()->compile($router->routes);

        $this->benchmark('compiled_static_match', static function () use ($tree): void {
            $tree->match(Method::GET, '/api/v1/static-25');
        });

        $this->benchmark('compiled_dynamic_match', static function () use ($tree): void {
            $tree->match(Method::GET, '/api/v1/users/42');
        });
    }

    private function benchRouteCompilation(): void
    {
        $routes = [];

        for ($i = 0; $i < 100; $i++) {
            $routes[] = Route::get("/api/v1/resource-{$i}", 'Controller::index', "r.{$i}");
        }

        for ($i = 0; $i < 50; $i++) {
            $routes[] = Route::get("/api/v1/dynamic-{$i}/{id}", 'Controller::show');
        }

        $compiler = new RouteCompiler();

        $this->benchmark('route_compilation', static function () use ($compiler, $routes): void {
            $compiler->compile($routes);
        });
    }

    /**
     * @param callable(): void $fn
     */
    private function benchmark(string $name, callable $fn): void
    {
        for ($i = 0; $i < $this->warmup; $i++) {
            $fn();
        }

        /** @var list<int> $timings */
        $timings = [];

        for ($i = 0; $i < $this->iterations; $i++) {
            $start = hrtime(true);
            $fn();
            $timings[] = hrtime(true) - $start;
        }

        sort($timings);

        $avgNs = array_sum($timings) / $this->iterations;

        $this->results[$name] = [
            'ops_per_sec' => round(1_000_000_000 / $avgNs, 1),
            'avg_ns' => round($avgNs, 1),
            'p50_ns' => (float) $timings[(int) ($this->iterations * 0.50)],
            'p95_ns' => (float) $timings[(int) ($this->iterations * 0.95)],
            'p99_ns' => (float) $timings[(int) ($this->iterations * 0.99)],
        ];
    }
}
