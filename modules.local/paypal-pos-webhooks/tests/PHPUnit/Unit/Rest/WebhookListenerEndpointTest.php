<?php

declare(strict_types=1);

use Brain\Monkey\Functions;
use MonkeryTestCase\BrainMonkeyWpTestCase;
use Psr\Log\LoggerInterface;
use Syde\PayPal\PointOfSale\PhpSdk\API\Webhooks\Entity\Payload;
use Syde\PayPal\PointOfSale\PhpSdk\API\Webhooks\Entity\PayloadFactory;
use Syde\PayPal\PointOfSale\Webhooks\Handler\WebhookHandler;
use Syde\PayPal\PointOfSale\Webhooks\ProcessedWebhookMessages;
use Syde\PayPal\PointOfSale\Webhooks\Rest\RequestFinisher;
use Syde\PayPal\PointOfSale\Webhooks\Rest\WebhookListenerEndpoint;

class WebhookListenerEndpointTest extends BrainMonkeyWpTestCase
{
    private $logger;
    private $payloadFactory;
    private $processedMessages;
    private $requestFinisher;
    private $handler;

    /** @var callable[] */
    private array $shutdownCallbacks = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->resetShutdownFlag();
        $this->shutdownCallbacks = [];

        $this->logger = Mockery::mock(LoggerInterface::class)->shouldIgnoreMissing();
        $this->payloadFactory = Mockery::mock(PayloadFactory::class);
        $this->processedMessages = Mockery::mock(ProcessedWebhookMessages::class);
        $this->requestFinisher = Mockery::mock(RequestFinisher::class)->shouldIgnoreMissing(true);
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

    protected function tearDown(): void
    {
        $this->resetShutdownFlag();

        parent::tearDown();
    }

    private function resetShutdownFlag(): void
    {
        (new ReflectionProperty(WebhookListenerEndpoint::class, 'shutDownCalled'))->setValue(null, false);
    }

    private function createTestee(): WebhookListenerEndpoint
    {
        return new WebhookListenerEndpoint(
            $this->logger,
            $this->payloadFactory,
            $this->processedMessages,
            $this->requestFinisher,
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

    private function deliver(WebhookListenerEndpoint $testee, Payload $payload): array
    {
        $this->payloadFactory->shouldReceive('fromArray')->once()->andReturn($payload);

        $request = Mockery::mock(WP_REST_Request::class);
        $request->allows('get_json_params')->andReturn([]);

        $response = $testee->callback($request);

        foreach ($this->shutdownCallbacks as $callback) {
            $callback();
        }
        $this->shutdownCallbacks = [];
        $this->resetShutdownFlag();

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
    public function testRedeliveredMessageIsHandledOnce(): void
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
    public function testDuplicateDeliveryLogsMessageAndEvent(): void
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
    public function testDistinctMessagesWithSamePayloadAreBothHandled(): void
    {
        $this->claimEachMessageOnce();
        $this->handler->shouldReceive('handle')->twice();
        $testee = $this->createTestee();

        $this->deliver($testee, $this->payload('message-1'));
        $this->deliver($testee, $this->payload('message-2'));
    }

    /**
     * GIVEN a new message
     * WHEN it is processed after the response
     * THEN the response is flushed before the handler runs
     */
    public function testResponseIsFlushedBeforeHandlerRuns(): void
    {
        $calls = [];
        $this->processedMessages->allows('claim')->andReturn(true);
        $this->requestFinisher->shouldReceive('finishRequest')->once()->andReturnUsing(
            static function () use (&$calls): bool {
                $calls[] = 'flush';

                return true;
            }
        );
        $this->handler->shouldReceive('handle')->once()->andReturnUsing(
            static function () use (&$calls): void {
                $calls[] = 'handle';
            }
        );

        $this->deliver($this->createTestee(), $this->payload('message-1'));

        self::assertSame(['flush', 'handle'], $calls);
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
