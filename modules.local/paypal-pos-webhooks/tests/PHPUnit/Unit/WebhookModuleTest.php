<?php

declare(strict_types=1);

namespace Syde\PayPal\PointOfSale\Webhooks\UnitTests;

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Mockery;
use MonkeryTestCase\BrainMonkeyWpTestCase;
use Psr\Container\ContainerInterface;
use stdClass;
use Syde\PayPal\PointOfSale\Container\WritableContainerInterface;
use Syde\PayPal\PointOfSale\Webhooks\Bootstrap;
use Syde\PayPal\PointOfSale\Webhooks\Rest\RejectedWebhookLogger;
use Syde\PayPal\PointOfSale\Webhooks\WebhookModule;
use Syde\PayPal\PointOfSale\Webhooks\WebhookStorageInterface;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Runs in a separate process because it aliases the WP_CLI class.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class WebhookModuleTest extends BrainMonkeyWpTestCase
{
    private const COMMAND_SERVICE = 'paypal-pos.webhook.cli';
    private const LOGGER_SERVICE = 'paypal-pos.webhook.rejection-logger';

    /** @var list<string> */
    private array $resolvedServices = [];

    /** @var list<array{0: string, 1: object}> */
    private array $registeredCommands = [];

    private object $command;

    private ?\Closure $cliInitCallback = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->command = new stdClass();

        $registeredCommands = &$this->registeredCommands;
        Mockery::mock('alias:WP_CLI')
            ->shouldReceive('add_command')
            ->andReturnUsing(static function (string $name, object $command) use (&$registeredCommands): void {
                $registeredCommands[] = [$name, $command];
            });

        $cliInitCallback = &$this->cliInitCallback;
        Actions\expectAdded('cli_init')->whenHappen(
            static function (callable $callback) use (&$cliInitCallback): void {
                $cliInitCallback = $callback;
            }
        );
    }

    /**
     * GIVEN the plugin loads its modules during plugins_loaded
     * WHEN the webhook module runs
     * THEN the CLI command service is not resolved and no command is registered yet
     * AND the registration is deferred to the cli_init action
     */
    public function testRunDefersCommandRegistrationUntilCliInit(): void
    {
        $result = (new WebhookModule())->run($this->container());

        static::assertTrue($result);
        static::assertNotContains(self::COMMAND_SERVICE, $this->resolvedServices);
        static::assertSame([], $this->registeredCommands);
        static::assertIsCallable($this->cliInitCallback);
    }

    /**
     * GIVEN the module deferred the command registration to cli_init
     * WHEN WP-CLI fires the cli_init action
     * THEN the "zettle webhook" command is registered with the resolved command service
     */
    public function testCliInitRegistersZettleWebhookCommandWithResolvedService(): void
    {
        (new WebhookModule())->run($this->container());
        static::assertIsCallable($this->cliInitCallback);

        ($this->cliInitCallback)();

        static::assertSame([['zettle webhook', $this->command]], $this->registeredCommands);
    }

    /**
     * GIVEN a REST request to a route other than the webhook listener
     * WHEN the rest_post_dispatch filter runs
     * THEN the response is returned unchanged
     * AND the rejection logger is never requested from the container
     */
    public function testRestDispatchOfOtherRouteReturnsResponseWithoutResolvingLogger(): void
    {
        $dispatch = $this->captureRestDispatchCallback($this->listenerContainer(null));
        $response = Mockery::mock(WP_REST_Response::class);

        $result = $dispatch($response, new stdClass(), $this->request('/wc/v3/products'));

        static::assertSame($response, $result);
        static::assertNotContains(self::LOGGER_SERVICE, $this->resolvedServices);
    }

    /**
     * GIVEN a REST request to the webhook listener route
     * WHEN the rest_post_dispatch filter runs
     * THEN the rejection logger is called once with the request and the response
     * AND the response is returned unchanged
     */
    public function testRestDispatchOfListenerRouteLogsRequestAndReturnsResponse(): void
    {
        $response = Mockery::mock(WP_REST_Response::class);
        $request = $this->request('/zettle/v1/webhook/listen');
        $logger = Mockery::mock(RejectedWebhookLogger::class);
        $logger->expects('log')->once()->with($request, $response);
        $dispatch = $this->captureRestDispatchCallback($this->listenerContainer($logger));

        $result = $dispatch($response, new stdClass(), $request);

        static::assertSame($response, $result);
    }

    /**
     * GIVEN a filter input that is not a REST response with a REST request
     * WHEN the rest_post_dispatch filter runs
     * THEN the input is returned unchanged
     * AND the rejection logger is never requested from the container
     *
     * @dataProvider unsupportedDispatchInputProvider
     */
    public function testRestDispatchOfUnsupportedInputReturnsItWithoutResolvingLogger(
        string $responseKind,
        string $requestKind
    ): void {
        $dispatch = $this->captureRestDispatchCallback($this->listenerContainer(null));
        $response = $responseKind === 'response'
            ? Mockery::mock(WP_REST_Response::class)
            : new WP_Error('boom');
        $request = $requestKind === 'request'
            ? $this->request('/zettle/v1/webhook/listen')
            : new stdClass();

        $result = $dispatch($response, new stdClass(), $request);

        static::assertSame($response, $result);
        static::assertNotContains(self::LOGGER_SERVICE, $this->resolvedServices);
    }

    public function unsupportedDispatchInputProvider(): array
    {
        return [
            'error instead of response' => ['error', 'request'],
            'request is not a REST request' => ['response', 'other'],
        ];
    }

    /**
     * GIVEN the webhook module runs
     * WHEN the plugin migration action fires
     * THEN a missing destination hash is added to the stored registration
     */
    public function testMigrationAddsMissingDestinationHashToStorage(): void
    {
        $migrations = [];
        Actions\expectAdded('paypal-point-of-sale.migrate')->whenHappen(
            static function (callable $added) use (&$migrations): void {
                $migrations[] = $added;
            }
        );
        $storage = Mockery::mock(WebhookStorageInterface::class);
        $storage->expects('addMissingDestinationHash')->once();
        $bootstrap = Mockery::mock(Bootstrap::class);
        $options = Mockery::mock(WritableContainerInterface::class);
        $options->allows('has')->andReturn(false);
        $container = Mockery::mock(ContainerInterface::class);
        $container->allows('get')->andReturnUsing(
            static fn(string $id): mixed => match ($id) {
                'paypal-pos.webhook.storage' => $storage,
                'paypal-pos.webhook.bootstrap' => $bootstrap,
                'paypal-pos.webhook.storage.container' => $options,
                'paypal-pos.webhook.storage.option' => 'webhook',
                default => new stdClass(),
            }
        );

        (new WebhookModule())->run($container);
        static::assertNotEmpty($migrations);

        foreach ($migrations as $migrate) {
            $migrate();
        }
    }

    /**
     * GIVEN a merchant whose stored webhook subscription lacks a configured event
     * WHEN the plugin migration action fires
     * THEN the webhook registration is activated once to subscribe the missing event
     *
     * @dataProvider incompleteSubscriptionProvider
     */
    public function testMigrationActivatesWebhookForMissingEvent(array $stored): void
    {
        $bootstrap = Mockery::mock(Bootstrap::class);
        $bootstrap->expects('activate')->once();

        $this->runMigrations($bootstrap, true, $stored, ['InventoryBalanceChanged', 'PurchaseCreated']);
    }

    public function incompleteSubscriptionProvider(): array
    {
        return [
            'newly added event missing' => [['eventNames' => ['InventoryBalanceChanged']]],
            'stored option has no event names' => [['destination' => 'https://example.com']],
        ];
    }

    /**
     * GIVEN a merchant whose stored webhook subscription covers every configured event
     * WHEN the plugin migration action fires
     * THEN the webhook registration is not activated, so no PayPal POS API call is made
     *
     * @dataProvider completeSubscriptionProvider
     */
    public function testMigrationSkipsActivationWhenNoEventIsMissing(array $stored): void
    {
        $bootstrap = Mockery::mock(Bootstrap::class);
        $bootstrap->expects('activate')->never();

        $this->runMigrations($bootstrap, true, $stored, ['InventoryBalanceChanged', 'PurchaseCreated']);
    }

    public function completeSubscriptionProvider(): array
    {
        return [
            'different order' => [['eventNames' => ['PurchaseCreated', 'InventoryBalanceChanged']]],
            'additional unconfigured event' => [
                ['eventNames' => ['PurchaseCreated', 'InventoryBalanceChanged', 'LegacyEvent']],
            ],
        ];
    }

    /**
     * GIVEN a merchant who has not registered a webhook yet
     * WHEN the plugin migration action fires
     * THEN the webhook registration is not activated, because onboarding registers it later
     */
    public function testMigrationSkipsActivationWhenNothingIsStored(): void
    {
        $bootstrap = Mockery::mock(Bootstrap::class);
        $bootstrap->expects('activate')->never();

        $this->runMigrations($bootstrap, false, null, ['InventoryBalanceChanged', 'PurchaseCreated']);
    }

    /**
     * @param list<string> $configuredEvents
     */
    private function runMigrations(
        Bootstrap $bootstrap,
        bool $hasStored,
        ?array $stored,
        array $configuredEvents
    ): void {
        $migrations = [];
        Actions\expectAdded('paypal-point-of-sale.migrate')->whenHappen(
            static function (callable $added) use (&$migrations): void {
                $migrations[] = $added;
            }
        );
        $storage = Mockery::mock(WebhookStorageInterface::class);
        $storage->allows('addMissingDestinationHash');
        $options = Mockery::mock(WritableContainerInterface::class);
        $options->allows('has')->with('webhook')->andReturn($hasStored);
        $options->allows('get')->with('webhook')->andReturn($stored);
        $container = Mockery::mock(ContainerInterface::class);
        $container->allows('get')->andReturnUsing(
            static fn(string $id): mixed => match ($id) {
                'paypal-pos.webhook.storage' => $storage,
                'paypal-pos.webhook.bootstrap' => $bootstrap,
                'paypal-pos.webhook.storage.container' => $options,
                'paypal-pos.webhook.storage.option' => 'webhook',
                'paypal-pos.webhook.config.events' => $configuredEvents,
                default => new stdClass(),
            }
        );

        (new WebhookModule())->run($container);
        static::assertNotEmpty($migrations);

        foreach ($migrations as $migrate) {
            $migrate();
        }
    }

    private function captureRestDispatchCallback(ContainerInterface $container): callable
    {
        $callback = null;
        Filters\expectAdded('rest_post_dispatch')->whenHappen(
            static function (callable $added) use (&$callback): void {
                $callback = $added;
            }
        );

        (new WebhookModule())->run($container);

        static::assertIsCallable($callback);

        return $callback;
    }

    private function request(string $route): WP_REST_Request
    {
        $request = Mockery::mock(WP_REST_Request::class);
        $request->allows('get_route')->andReturn($route);

        return $request;
    }

    private function listenerContainer(?RejectedWebhookLogger $logger): ContainerInterface
    {
        $resolved = &$this->resolvedServices;
        $bootstrap = Mockery::mock(Bootstrap::class);

        $container = Mockery::mock(ContainerInterface::class);
        $container->allows('get')->andReturnUsing(
            static function (string $id) use (&$resolved, $logger, $bootstrap): mixed {
                $resolved[] = $id;

                return match ($id) {
                    'paypal-pos.webhook.listener.namespace' => 'zettle/v1',
                    'paypal-pos.webhook.listener.route' => '/webhook/listen',
                    self::LOGGER_SERVICE => $logger,
                    'paypal-pos.webhook.bootstrap' => $bootstrap,
                    default => new stdClass(),
                };
            }
        );

        return $container;
    }

    private function container(): ContainerInterface
    {
        $resolved = &$this->resolvedServices;
        $command = $this->command;
        $bootstrap = Mockery::mock(Bootstrap::class);

        $container = Mockery::mock(ContainerInterface::class);
        $container->allows('get')->andReturnUsing(
            static function (string $id) use (&$resolved, $command, $bootstrap): object {
                $resolved[] = $id;

                switch ($id) {
                    case self::COMMAND_SERVICE:
                        return $command;
                    case 'paypal-pos.webhook.bootstrap':
                        return $bootstrap;
                    default:
                        return new stdClass();
                }
            }
        );

        return $container;
    }
}
