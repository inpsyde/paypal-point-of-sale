<?php

declare(strict_types=1);

namespace Syde\PayPal\PointOfSale\Webhooks\UnitTests;

use Brain\Monkey\Functions;
use Inpsyde\Queue\Queue\Job\JobRepository;
use Mockery;
use MonkeryTestCase\BrainMonkeyWpTestCase;
use Psr\Container\ContainerInterface;
use Syde\PayPal\PointOfSale\Container\WritableContainerInterface;
use Syde\PayPal\PointOfSale\Webhooks\Job\WebhookRegistrationJob;

class ServicesTest extends BrainMonkeyWpTestCase
{
    private string|false $originalNgrokHost;

    protected function setUp(): void
    {
        parent::setUp();

        Functions\when('wp_parse_url')->alias('parse_url');

        $this->originalNgrokHost = getenv('NGROK_HOST');
        putenv('NGROK_HOST');
    }

    protected function tearDown(): void
    {
        if ($this->originalNgrokHost === false) {
            putenv('NGROK_HOST');
        } else {
            putenv('NGROK_HOST=' . $this->originalNgrokHost);
        }

        parent::tearDown();
    }

    /**
     * GIVEN the REST URL of the listener uses http and an unusual form
     * WHEN the listener URL service is resolved
     * THEN only the scheme is changed to https
     * AND the rest of the URL is not normalized
     */
    public function testListenerUrlOnlyUpgradesSchemeToHttps(): void
    {
        Functions\when('rest_url')->justReturn('http://Shop.Example:443/my shop/wp-json/zettle/v1/webhook/listen');

        static::assertSame(
            'https://Shop.Example:443/my shop/wp-json/zettle/v1/webhook/listen',
            $this->listenerUrl()
        );
    }

    /**
     * GIVEN a listener URL that is not in normalized form
     * WHEN the webhook destination service is resolved
     * THEN the destination has lowercase host, default port dropped and encoded path
     *
     * @dataProvider listenerUrlProvider
     */
    public function testDestinationIsNormalizedListenerUrl(string $listenerUrl, string $expected): void
    {
        $services = require dirname(__DIR__, 3) . '/services.php';
        $container = Mockery::mock(ContainerInterface::class);
        $container->allows('get')->with('paypal-pos.webhook.listener.url')->andReturn($listenerUrl);

        static::assertSame($expected, $services['paypal-pos.webhook.destination']($container));
    }

    public function listenerUrlProvider(): array
    {
        return [
            'normalized url stays unchanged' => [
                'https://shop.example/wp-json/zettle/v1/webhook/listen',
                'https://shop.example/wp-json/zettle/v1/webhook/listen',
            ],
            'host is lowercased' => [
                'https://Shop.Example/wp-json/zettle/v1/webhook/listen',
                'https://shop.example/wp-json/zettle/v1/webhook/listen',
            ],
            'default https port is dropped' => [
                'https://Shop.Example:443/wp-json/zettle/v1/webhook/listen',
                'https://shop.example/wp-json/zettle/v1/webhook/listen',
            ],
            'other port is kept' => [
                'https://shop.example:8443/wp-json/zettle/v1/webhook/listen',
                'https://shop.example:8443/wp-json/zettle/v1/webhook/listen',
            ],
            'path is percent-encoded' => [
                'https://shop.example/my shop/wp-json/zettle/v1/webhook/listen',
                'https://shop.example/my%20shop/wp-json/zettle/v1/webhook/listen',
            ],
        ];
    }

    /**
     * GIVEN the NGROK_HOST environment variable is set
     * WHEN the listener URL service is resolved
     * THEN the host of the URL is replaced by the ngrok host
     */
    public function testListenerUrlUsesNgrokHostWhenSet(): void
    {
        putenv('NGROK_HOST=abc123.ngrok.example');
        Functions\when('rest_url')->justReturn('http://shop.example/wp-json/zettle/v1/webhook/listen');

        static::assertSame(
            'https://abc123.ngrok.example/wp-json/zettle/v1/webhook/listen',
            $this->listenerUrl()
        );
    }

    /**
     * GIVEN the queue holds a number of webhook registration jobs
     * WHEN the registration-pending callable is called
     * THEN it reports whether at least one such job is queued
     *
     * @dataProvider queuedRegistrationJobCountProvider
     */
    public function testRegistrationPendingReflectsQueuedJobCount(int $count, bool $expected): void
    {
        $repository = Mockery::mock(JobRepository::class);
        $repository->allows('count')->andReturn($count);

        static::assertSame($expected, $this->registrationPendingCallable($repository)());
    }

    public function queuedRegistrationJobCountProvider(): array
    {
        return [
            'one queued job is pending' => [1, true],
            'several queued jobs are pending' => [3, true],
            'no queued job is not pending' => [0, false],
        ];
    }

    /**
     * GIVEN a job repository
     * WHEN the registration-pending callable is called
     * THEN only jobs of the webhook registration type are counted
     */
    public function testRegistrationPendingCountsOnlyWebhookRegistrationJobs(): void
    {
        $repository = Mockery::mock(JobRepository::class);
        $countedTypes = null;
        $repository->allows('count')->andReturnUsing(
            static function (array $types) use (&$countedTypes): int {
                $countedTypes = $types;

                return 0;
            }
        );

        $this->registrationPendingCallable($repository)();

        static::assertSame([WebhookRegistrationJob::TYPE], $countedTypes);
    }

    /**
     * GIVEN the registration-pending service is resolved
     * WHEN the callable has not been called yet
     * THEN the job repository is not queried
     */
    public function testRegistrationPendingDoesNotQueryRepositoryUntilCalled(): void
    {
        $queried = false;
        $repository = Mockery::mock(JobRepository::class);
        $repository->allows('count')->andReturnUsing(static function () use (&$queried): int {
            $queried = true;

            return 0;
        });

        $callable = $this->registrationPendingCallable($repository);

        static::assertFalse($queried);

        $callable();

        static::assertTrue($queried);
    }

    /**
     * GIVEN WordPress has not set up its rewrite rules, so rest_url() must not be called
     * WHEN the webhook storage service is resolved and the migration adds the missing destination hash
     * THEN the webhook config and the listener URL are never requested
     * AND the stored hash is added
     */
    public function testStorageServiceIsUsableWithoutResolvingWebhookConfig(): void
    {
        Functions\expect('rest_url')->never();

        $requested = [];
        $destination = 'https://shop.example/listen';
        $optionContainer = Mockery::mock(WritableContainerInterface::class);
        $optionContainer->allows('has')->with('paypal-pos.webhook.listener')->andReturn(true);
        $optionContainer->allows('get')
            ->with('paypal-pos.webhook.listener')
            ->andReturn(['destination' => $destination]);
        $optionContainer->expects('set')->with(
            'paypal-pos.webhook.listener',
            ['destination' => $destination, 'destinationHash' => md5($destination)]
        );
        $services = [
            'paypal-pos.webhook.storage.container' => $optionContainer,
            'paypal-pos.webhook.storage.option' => 'paypal-pos.webhook.listener',
        ];
        $container = Mockery::mock(ContainerInterface::class);
        $container->allows('get')->andReturnUsing(
            static function (string $id) use (&$requested, $services): mixed {
                $requested[] = $id;

                return $services[$id];
            }
        );
        $definitions = require dirname(__DIR__, 3) . '/services.php';

        $storage = $definitions['paypal-pos.webhook.storage']($container);
        $storage->addMissingDestinationHash();

        static::assertNotContains('paypal-pos.webhook.config', $requested);
        static::assertNotContains('paypal-pos.webhook.listener.url', $requested);
    }

    private function registrationPendingCallable(JobRepository $repository): callable
    {
        $services = require dirname(__DIR__, 3) . '/services.php';
        $container = Mockery::mock(ContainerInterface::class);
        $container->allows('get')->with('inpsyde.queue.repository')->andReturn($repository);

        return $services['paypal-pos.webhook.is-registration-pending']($container);
    }

    private function listenerUrl(): string
    {
        $services = require dirname(__DIR__, 3) . '/services.php';

        $container = Mockery::mock(ContainerInterface::class);
        $container->allows('get')->with('paypal-pos.webhook.listener.namespace')->andReturn('zettle/v1');
        $container->allows('get')->with('paypal-pos.webhook.listener.route')->andReturn('/webhook/listen');

        return $services['paypal-pos.webhook.listener.url']($container);
    }
}
