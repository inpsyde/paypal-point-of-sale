<?php

declare(strict_types=1);

use Brain\Monkey\Functions;
use MonkeryTestCase\BrainMonkeyWpTestCase;
use Syde\PayPal\PointOfSale\Webhooks\Rest\RequestFinisher;

/**
 * Each test runs in its own process: once defined, a function stays defined and would
 * change which server function the finisher finds in the next test.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class RequestFinisherTest extends BrainMonkeyWpTestCase
{
    /**
     * GIVEN the server is PHP-FPM
     * WHEN the response is flushed
     * THEN the request is finished through FastCGI
     */
    public function testUsesFastcgiWhenAvailable(): void
    {
        Functions\expect('fastcgi_finish_request')->once()->andReturn(true);

        self::assertTrue((new RequestFinisher())->finishRequest());
    }

    /**
     * GIVEN the server is LiteSpeed
     * WHEN the response is flushed
     * THEN the request is finished through LiteSpeed
     */
    public function testUsesLitespeedWhenFastcgiMissing(): void
    {
        Functions\expect('litespeed_finish_request')->once()->andReturn(true);

        self::assertTrue((new RequestFinisher())->finishRequest());
    }

    /**
     * GIVEN the server cannot finish a request early
     * WHEN the response is flushed
     * THEN nothing is flushed and false is returned
     */
    public function testReturnsFalseWithoutServerSupport(): void
    {
        self::assertFalse((new RequestFinisher())->finishRequest());
    }
}
