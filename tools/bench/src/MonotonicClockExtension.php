<?php

declare(strict_types=1);

namespace Pulsar\Tooling\Bench;

use Override;
use PhpBench\DependencyInjection\Container;
use PhpBench\DependencyInjection\ExtensionInterface;
use PhpBench\Executor\Benchmark\TemplateExecutor;
use PhpBench\Executor\CompositeExecutor;
use PhpBench\Executor\Method\ErrorHandlingExecutorDecorator;
use PhpBench\Executor\Method\RemoteMethodExecutor;
use PhpBench\Extension\RunnerExtension;
use PhpBench\Remote\Launcher;
use Symfony\Component\OptionsResolver\OptionsResolver;

use function assert;

/**
 * Registers the `monotonic` PHPBench executor: the stock remote executor timed with
 * hrtime(), so a wall-clock step can neither skew a budget nor yield a negative time.
 */
final class MonotonicClockExtension implements ExtensionInterface
{
    public const string EXECUTOR = 'monotonic';

    #[Override]
    public function load(Container $container): void
    {
        $container->register(
            self::class . '.executor',
            static fn(Container $container): CompositeExecutor => new CompositeExecutor(
                new TemplateExecutor(self::launcher($container), __DIR__ . '/monotonic.template'),
                new ErrorHandlingExecutorDecorator(self::methodExecutor($container)),
            ),
            [RunnerExtension::TAG_EXECUTOR => ['name' => self::EXECUTOR]],
        );
    }

    #[Override]
    public function configure(OptionsResolver $resolver): void {}

    private static function launcher(Container $container): Launcher
    {
        $launcher = $container->get(Launcher::class);
        assert($launcher instanceof Launcher);

        return $launcher;
    }

    private static function methodExecutor(Container $container): RemoteMethodExecutor
    {
        $executor = $container->get(RemoteMethodExecutor::class);
        assert($executor instanceof RemoteMethodExecutor);

        return $executor;
    }
}
