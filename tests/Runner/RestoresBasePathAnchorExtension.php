<?php

declare(strict_types=1);

namespace Pulsar\Tests\Runner;

use Override;
use PHPUnit\Event\Test\PreparationStarted;
use PHPUnit\Event\Test\PreparationStartedSubscriber;
use PHPUnit\Event\TestSuite\Started;
use PHPUnit\Event\TestSuite\StartedSubscriber;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

use function getenv;
use function putenv;

/**
 * Restores the PULSAR_BASE_PATH the run started with, "unset" included, before every suite and test, so
 * no test decides where the next one resolves its paths. `beStrictAboutChangesToGlobalState` cannot see
 * it: sebastian/global-state never snapshots the process environment.
 */
final class RestoresBasePathAnchorExtension implements Extension
{
    /** The one variable every path helper in the framework reads. */
    public const string VARIABLE = 'PULSAR_BASE_PATH';

    #[Override]
    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        $anchor = getenv(self::VARIABLE);

        $facade->registerSubscriber(
            new class ($anchor) implements StartedSubscriber {
                public function __construct(private readonly false|string $anchor) {}

                #[Override]
                public function notify(Started $event): void
                {
                    RestoresBasePathAnchorExtension::restore($this->anchor);
                }
            },
        );

        $facade->registerSubscriber(
            new class ($anchor) implements PreparationStartedSubscriber {
                public function __construct(private readonly false|string $anchor) {}

                #[Override]
                public function notify(PreparationStarted $event): void
                {
                    RestoresBasePathAnchorExtension::restore($this->anchor);
                }
            },
        );
    }

    /**
     * Put the variable back to the value captured at bootstrap, unset included.
     */
    public static function restore(false|string $anchor): void
    {
        if ($anchor === false || $anchor === '') {
            putenv(self::VARIABLE);

            return;
        }

        putenv(self::VARIABLE . '=' . $anchor);
    }
}
