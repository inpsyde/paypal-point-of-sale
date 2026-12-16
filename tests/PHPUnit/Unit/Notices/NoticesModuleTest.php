<?php

declare(strict_types=1);

namespace Syde\PayPal\PointOfSale\Tests\Unit\Notices;

use Brain\Monkey\Functions;
use Mockery;
use Psr\Container\ContainerInterface;
use Syde\PayPal\PointOfSale\Notices\NoticesModule;
use Syde\PayPal\PointOfSale\Test\MonkeryTestCase;

class NoticesModuleTest extends MonkeryTestCase
{
    /**
     * GIVEN an admin request
     * WHEN the notices module runs
     * THEN the dismiss callback is hooked onto admin_init
     */
    public function testRunHooksDismissCallbackOnAdminInit(): void
    {
        Functions\when('is_admin')->justReturn(true);
        $dismiss = static function (): void {
        };
        $container = Mockery::mock(ContainerInterface::class);
        $container->allows('get')->with('paypal-pos.notices.dismiss-shared-links-repaired')->andReturn($dismiss);

        (new NoticesModule())->run($container);

        self::assertSame(10, has_action('admin_init', $dismiss));
    }
}
