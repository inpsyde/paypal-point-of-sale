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
     * GIVEN PayPal POS delivers the same message twice
     * WHEN both deliveries are received
     * THEN the handler applies the message once
     * AND the second delivery is still answered with 200
     */
    public function testRedeliveryHandledOnce(): void
    {
        $this->claimEachMessageOnce();
        $this->processedMessages->allows('release');
        $this->handler->shouldReceive('handle')->once();
        $testee = $this->createTestee();
        $payload = $this->payload('message-1');

        $this->deliver($testee, $payload);
        $response = $this->deliver($testee, $payload);

        self::assertSame(['status' => 200], $response);
    }

    /**
     * GIVEN a message was already received
     * WHEN it is delivered again
     * THEN the skipped duplicate is logged with its message ID and event name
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
     * GIVEN two different messages carry identical payloads
     * WHEN both are delivered
     * THEN the handler applies both
     */
    public function testDistinctMessagesBothHandled(): void
    {
        $this->claimEachMessageOnce();
        $this->handler->shouldReceive('handle')->twice();
        $testee = $this->createTestee();

        $this->deliver($testee, $this->payload('message-1'));
        $this->deliver($testee, $this->payload('message-2'));
    }

    /**
     * GIVEN a new message
     * WHEN it is received
     * THEN the endpoint answers 200 without running the handler
     * AND the handler runs when the deferred work runs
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
     * GIVEN one endpoint instance serves two different messages in the same process
     * WHEN the deferred work of each runs
     * THEN the handler applies both messages
     */
    public function testHandlesSecondMessageInSameProcess(): void
    {
        $this->claimEachMessageOnce();
        $handled = [];
        $this->handler->allows('handle')->andReturnUsing(
            static function (Payload $payload) use (&$handled): void {
                $handled[] = $payload->messageId();
            }
        );
        $testee = $this->createTestee();

        $this->receive($testee, $this->payload('message-1'));
        $this->receive($testee, $this->payload('message-2'));
        $this->runShutdown();

        self::assertSame(['message-1', 'message-2'], $handled);
    }

    /**
     * GIVEN a handler fails on a claimed message
     * WHEN the message is processed
     * THEN the claim is released so a redelivery can apply it
     */
    public function testFailingHandlerReleasesClaim(): void
    {
        $this->processedMessages->allows('claim')->andReturn(true);
        $this->handler->allows('handle')->andThrow(new RuntimeException('boom'));
        $this->processedMessages->shouldReceive('release')->once()->with('message-1');

        $this->deliver($this->createTestee(), $this->payload('message-1'));
    }

    /**
     * GIVEN a handler succeeds on a claimed message
     * WHEN the message is processed
     * THEN the claim is kept
     */
    public function testSuccessfulHandlerKeepsClaim(): void
    {
        $this->processedMessages->allows('claim')->andReturn(true);
        $this->handler->shouldReceive('handle')->once();
        $this->processedMessages->shouldNotReceive('release');

        $this->deliver($this->createTestee(), $this->payload('message-1'));
    }
}
