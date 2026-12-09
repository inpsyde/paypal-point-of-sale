<?php

declare(strict_types=1);

namespace Syde\PayPal\PointOfSale\Tests\Unit\Notices;

use Brain\Monkey\Functions;
use Mockery;
use Psr\Container\ContainerInterface;
use Syde\PayPal\PointOfSale\Container\ArrayContainer;
use Syde\PayPal\PointOfSale\Notices\Notice\Admin\SharedLinksRepairedNotice;
use Syde\PayPal\PointOfSale\Test\MonkeryTestCase;

class SharedLinksRepairedServicesTest extends MonkeryTestCase
{
    protected function tearDown(): void
    {
        unset($_GET[SharedLinksRepairedNotice::DISMISS_ARG]);

        parent::tearDown();
    }

    /**
     * GIVEN no dismissal was stored yet
     * WHEN the acknowledged count is resolved
     * THEN it is 0
     */
    public function testAcknowledgedCountDefaultsToZero(): void
    {
        $service = $this->service('paypal-pos.notices.shared-link-repairs.acknowledged-count', new ArrayContainer([]));

        self::assertSame(0, $service);
    }

    /**
     * GIVEN a stored dismissal count of "2"
     * WHEN the acknowledged count is resolved
     * THEN it is the integer 2
     */
    public function testAcknowledgedCountIsReadAsInteger(): void
    {
        $setupInfo = new ArrayContainer([SharedLinksRepairedNotice::ACKNOWLEDGED_KEY => '2']);

        self::assertSame(2, $this->service('paypal-pos.notices.shared-link-repairs.acknowledged-count', $setupInfo));
    }

    /**
     * GIVEN a request without the dismiss argument
     * WHEN admin_init runs the dismiss callback
     * THEN nothing is stored and no nonce check happens
     */
    public function testDismissIgnoresRequestWithoutDismissArgument(): void
    {
        Functions\when('current_user_can')->justReturn(true);
        Functions\expect('check_admin_referer')->never();
        $setupInfo = new ArrayContainer([]);

        ($this->service('paypal-pos.notices.dismiss-shared-links-repaired', $setupInfo))();

        self::assertFalse($setupInfo->has(SharedLinksRepairedNotice::ACKNOWLEDGED_KEY));
    }

    /**
     * GIVEN a dismiss request from a user who cannot manage WooCommerce
     * WHEN admin_init runs the dismiss callback
     * THEN nothing is stored
     */
    public function testDismissIgnoresUserWithoutCapability(): void
    {
        $_GET[SharedLinksRepairedNotice::DISMISS_ARG] = '1';
        Functions\when('current_user_can')->justReturn(false);
        Functions\expect('check_admin_referer')->never();
        $setupInfo = new ArrayContainer([]);

        ($this->service('paypal-pos.notices.dismiss-shared-links-repaired', $setupInfo))();

        self::assertFalse($setupInfo->has(SharedLinksRepairedNotice::ACKNOWLEDGED_KEY));
    }

    /**
     * GIVEN a dismiss request from a capable user and two recorded repairs
     * WHEN admin_init runs the dismiss callback
     * THEN the nonce is verified once
     * AND the number of recorded repairs is stored as acknowledged
     */
    public function testDismissStoresNumberOfRecordedRepairs(): void
    {
        $_GET[SharedLinksRepairedNotice::DISMISS_ARG] = '1';
        Functions\when('current_user_can')->justReturn(true);
        Functions\expect('check_admin_referer')->once()->with(SharedLinksRepairedNotice::DISMISS_ACTION);
        $setupInfo = new ArrayContainer([]);

        ($this->service('paypal-pos.notices.dismiss-shared-links-repaired', $setupInfo))();

        self::assertSame(2, $setupInfo->get(SharedLinksRepairedNotice::ACKNOWLEDGED_KEY));
    }

    private function service(string $id, ArrayContainer $setupInfo)
    {
        $services = require dirname(__DIR__, 4) . '/modules.local/paypal-pos-notices/services.php';

        $container = Mockery::mock(ContainerInterface::class);
        $container->allows('get')->with('paypal-pos.setup-info')->andReturn($setupInfo);
        $container->allows('get')->with('paypal-pos.sync.shared-link-repairs')->andReturn(
            [['kept' => 1, 'relinked' => [2]], ['kept' => 4, 'relinked' => [5]]]
        );

        return $services[$id]($container);
    }
}
