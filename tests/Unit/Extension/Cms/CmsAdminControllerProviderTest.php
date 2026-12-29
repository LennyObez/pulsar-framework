<?php

declare(strict_types=1);

namespace Pulsar\Tests\Unit\Extension\Cms;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Pulsar\Auth\Authorization\GateInterface;
use Pulsar\Auth\TwoFactor\RecoveryCodeGenerator;
use Pulsar\Auth\TwoFactor\TotpGenerator;
use Pulsar\Auth\TwoFactor\TotpVerifier;
use Pulsar\Container\Container;
use Pulsar\Extension\Cms\Account\AccountSectionRegistry;
use Pulsar\Extension\Cms\CmsAdminControllerProvider;
use Pulsar\Extension\Cms\Commerce\CouponRepositoryInterface;
use Pulsar\Extension\Cms\Commerce\CustomerRepositoryInterface;
use Pulsar\Extension\Cms\Commerce\DigitalAssetRepositoryInterface;
use Pulsar\Extension\Cms\Commerce\ProductRepositoryInterface;
use Pulsar\Extension\Cms\Commerce\PromotionRepositoryInterface;
use Pulsar\Extension\Cms\Config\CmsConfig;
use Pulsar\Extension\Cms\Content\ContentRepositoryInterface;
use Pulsar\Extension\Cms\FieldRegistry\FieldRegistryRepositoryInterface;
use Pulsar\Extension\Cms\Http\Controller\Admin\TwoFactorController;
use Pulsar\Extension\Cms\Media\MediaDiskInterface;
use Pulsar\Extension\Cms\Media\MediaRepositoryInterface;
use Pulsar\Extension\Cms\Media\MediaServiceInterface;
use Pulsar\Extension\Cms\Navigation\MenuRepositoryInterface;
use Pulsar\Extension\Cms\Search\SearchServiceInterface;
use Pulsar\Extension\Cms\Seo\RedirectManagerInterface;
use Pulsar\Extension\Cms\Seo\SitemapGeneratorInterface;
use Pulsar\Extension\Cms\Taxonomy\TaxonomyRepositoryInterface;
use Pulsar\Extension\Cms\Taxonomy\TaxonomyServiceInterface;
use Pulsar\Extension\Cms\Tools\BackupServiceInterface;
use Pulsar\Extension\Cms\Tools\ToolsServiceInterface;
use Pulsar\Extension\Cms\Users\CmsUserRepositoryInterface;
use ReflectionProperty;

/**
 * The CMS enrols and verifies with the TOTP services the auth wiring configured, so
 * a code issued by one side is read by the other with the same digits and period.
 */
#[CoversClass(CmsAdminControllerProvider::class)]
final class CmsAdminControllerProviderTest extends TestCase
{
    /**
     * The ports every always-registered admin controller resolves; a stub each.
     *
     * @var list<class-string>
     */
    private const array REQUIRED_PORTS = [
        GateInterface::class,
        FieldRegistryRepositoryInterface::class,
        MenuRepositoryInterface::class,
        TaxonomyRepositoryInterface::class,
        ContentRepositoryInterface::class,
        TaxonomyServiceInterface::class,
        MediaRepositoryInterface::class,
        MediaServiceInterface::class,
        SearchServiceInterface::class,
        RedirectManagerInterface::class,
        SitemapGeneratorInterface::class,
        ProductRepositoryInterface::class,
        PromotionRepositoryInterface::class,
        CouponRepositoryInterface::class,
        DigitalAssetRepositoryInterface::class,
        MediaDiskInterface::class,
        ToolsServiceInterface::class,
        BackupServiceInterface::class,
        CmsUserRepositoryInterface::class,
        CustomerRepositoryInterface::class,
    ];

    #[Test]
    public function theConfiguredTotpServicesReachTheTwoFactorController(): void
    {
        $generator = new TotpGenerator(codeDigits: 8, period: 60);
        $verifier = new TotpVerifier($generator, window: 2);
        $recovery = new RecoveryCodeGenerator(bytesPerCode: 4);

        $container = $this->container();
        $container->instance(TotpGenerator::class, $generator);
        $container->instance(TotpVerifier::class, $verifier);
        $container->instance(RecoveryCodeGenerator::class, $recovery);

        new CmsAdminControllerProvider()->register($container, new CmsConfig(), null);
        $controller = $container->get(TwoFactorController::class);

        foreach (['totpGenerator' => $generator, 'totpVerifier' => $verifier, 'recoveryCodeGenerator' => $recovery] as $property => $configured) {
            self::assertSame($configured, new ReflectionProperty($controller, $property)->getValue($controller), $property);
        }
    }

    #[Test]
    public function defaultsServeWhenNothingIsConfigured(): void
    {
        $container = $this->container();

        new CmsAdminControllerProvider()->register($container, new CmsConfig(), null);
        $controller = $container->get(TwoFactorController::class);
        $generator = new ReflectionProperty($controller, 'totpGenerator')->getValue($controller);

        self::assertInstanceOf(TotpGenerator::class, $generator);
        self::assertSame(6, $generator->digits());
    }

    private function container(): Container
    {
        $container = new Container();

        foreach (self::REQUIRED_PORTS as $port) {
            $container->instance($port, $this->createStub($port));
        }

        $container->instance(AccountSectionRegistry::class, new AccountSectionRegistry());

        return $container;
    }
}
