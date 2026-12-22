<?php

declare(strict_types=1);

use Brain\Monkey\Functions;
use MonkeryTestCase\BrainMonkeyWpTestCase;
use Psr\Log\LoggerInterface;
use Syde\PayPal\PointOfSale\PhpSdk\API\Webhooks\Entity\Payload;
use Syde\PayPal\PointOfSale\PhpSdk\API\Webhooks\Entity\PayloadFactory;
use Syde\PayPal\PointOfSale\Webhooks\Handler\WebhookHandler;
use Syde\PayPal\PointOfSale\Webhooks\ProcessedWebhookMessages;
use Syde\PayPal\PointOfSale\Webhooks\Rest\AfterResponse;
use Syde\PayPal\PointOfSale\Webhooks\Rest\WebhookListenerEndpoint;

class WebhookListenerEndpointTest extends BrainMonkeyWpTestCase
{
    private $logger;
    private $payloadFactory;
    private $processedMessages;
    private AfterResponse $afterResponse;
    private $handler;

    /** @var callable[] */
    private array $shutdownCallbacks = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->shutdownCallbacks = [];

        $this->logger = Mockery::mock(LoggerInterface::class)->shouldIgnoreMissing();
        $this->payloadFactory = Mockery::mock(PayloadFactory::class);
        $this->processedMessages = Mockery::mock(ProcessedWebhookMessages::class);
        $this->afterResponse = new AfterResponse($this->logger);
        $this->handler = Mockery::mock(WebhookHandler::class);
        $this->handler->allows('accepts')->andReturn(true);

        Functions\when('add_action')->alias(
            function (string $hook, callable $callback): void {
                if ($hook === 'shutdown') {
                    $this->shutdownCallbacks[] = $callback;
                }
            }
        );
    }

    private function createTestee(): WebhookListenerEndpoint
    {
        return new WebhookListenerEndpoint(
            $this->logger,
            $this->payloadFactory,
            $this->processedMessages,
            $this->afterResponse,
            $this->handler
        );
    }

    private function payload(string $messageId, string $eventName = 'InventoryBalanceChanged'): Payload
    {
        $payload = Mockery::mock(Payload::class);
        $payload->allows('messageId')->andReturn($messageId);
        $payload->allows('eventName')->andReturn($eventName);
        $payload->allows('payload')->andReturn(['same' => 'body']);

        return $payload;
    }

    private function receive(WebhookListenerEndpoint $testee, Payload $payload): array
    {
        $this->payloadFactory->shouldReceive('fromArray')->once()->andReturn($payload);

        $request = Mockery::mock(WP_REST_Request::class);
        $request->allows('get_json_params')->andReturn([]);

        return $testee->callback($request);
    }

    private function runShutdown(): void
    {
        $callbacks = $this->shutdownCallbacks;
        $this->shutdownCallbacks = [];

        foreach ($callbacks as $callback) {
            $callback();
        }
    }

    private function deliver(WebhookListenerEndpoint $testee, Payload $payload): array
    {
        $response = $this->receive($testee, $payload);
        $this->runShutdown();

        return $response;
    }

    private function claimEachMessageOnce(): void
    {
        $seen = [];
        $this->processedMessages->allows('claim')->andReturnUsing(
            static function (string $messageId) use (&$seen): bool {
                $isNew = !isset($seen[$messageId]);
                $seen[$messageId] = true;

                return $isNew;
            }
        );
    }

    /**
     * GIVEN the same message twice
     * WHEN both are received
     * THEN it is handled once
     * AND both get a 200
     */
    public function testRedeliveryHandledOnce(): void
    {
        $this->claimEachMessageOnce();
        $this->handler->shouldReceive('handle')->once();
        $testee = $this->createTestee();
        $payload = $this->payload('message-1');

        $this->deliver($testee, $payload);
        $response = $this->deliver($testee, $payload);

        self::assertSame(['status' => 200], $response);
    }

    /**
     * GIVEN a redelivered message
     * WHEN it is received
     * THEN its ID and event name are logged
     */
    public function testDuplicateIsLogged(): void
    {
        $this->processedMessages->allows('claim')->andReturn(false);
        $this->logger = Mockery::mock(LoggerInterface::class)->shouldIgnoreMissing();
        $this->logger->shouldReceive('info')
            ->once()
            ->with(Mockery::on(
                static fn($message): bool => str_contains($message, 'message-1')
                    && str_contains($message, 'ProductUpdated')
            ));

        $this->deliver($this->createTestee(), $this->payload('message-1', 'ProductUpdated'));
    }

    /**
     * GIVEN two messages with identical payloads in one request
     * WHEN shutdown runs
     * THEN both are handled
     */
    public function testDistinctMessagesBothHandled(): void
    {
        $this->claimEachMessageOnce();
        $this->handler->shouldReceive('handle')->twice();
        $testee = $this->createTestee();

        $this->receive($testee, $this->payload('message-1'));
        $this->receive($testee, $this->payload('message-2'));
        $this->runShutdown();
    }

    /**
     * GIVEN a new message
     * WHEN it is received
     * THEN it gets a 200 before it is handled
     */
    public function testHandlesAfterResponse(): void
    {
        $handled = 0;
        $this->processedMessages->allows('claim')->andReturn(true);
        $this->handler->allows('handle')->andReturnUsing(
            static function () use (&$handled): void {
                $handled++;
            }
        );

        $response = $this->receive($this->createTestee(), $this->payload('message-1'));
        self::assertSame(['status' => 200], $response);
        self::assertSame(0, $handled);

        $this->runShutdown();
        self::assertSame(1, $handled);
    }

    /**
     * GIVEN a failing handler
     * WHEN the message is handled
     * THEN one error logs the dropped ID and event name
     */
    public function testFailingHandlerLogsDrop(): void
    {
        $this->processedMessages->allows('claim')->andReturn(true);
        $this->handler->allows('handle')->andThrow(new RuntimeException('boom'));
        $this->logger->shouldReceive('error')
            ->once()
            ->with(Mockery::on(
                static fn($message): bool => str_contains($message, 'message-1')
                    && str_contains($message, 'InventoryBalanceChanged')
            ));

        $this->deliver($this->createTestee(), $this->payload('message-1'));
    }
}
