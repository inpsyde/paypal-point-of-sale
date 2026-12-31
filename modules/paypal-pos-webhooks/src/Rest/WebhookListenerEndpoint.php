<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Webhooks\Rest;

use Syde\Vendor\Zettle\Inpsyde\Queue\ExceptionLoggingTrait;
use Syde\Vendor\Zettle\Psr\Log\LoggerInterface;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\API\Webhooks\Entity\Payload;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\API\Webhooks\Entity\PayloadFactory;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Webhooks\Handler\WebhookHandler;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Webhooks\ProcessedWebhookMessages;
use Throwable;
use WP_REST_Request;
use WP_REST_Server;

class WebhookListenerEndpoint implements Endpoint
{
    use ExceptionLoggingTrait;

    private LoggerInterface $logger;

    private PayloadFactory $payloadFactory;

    private ProcessedWebhookMessages $processedMessages;

    private AfterResponse $afterResponse;

    /**
     * @var WebhookHandler[]
     */
    private array $handlers;

    public function __construct(
        LoggerInterface $logger,
        PayloadFactory $payloadFactory,
        ProcessedWebhookMessages $processedMessages,
        AfterResponse $afterResponse,
        WebhookHandler ...$handlers
    ) {

        $this->logger = $logger;
        $this->payloadFactory = $payloadFactory;
        $this->processedMessages = $processedMessages;
        $this->afterResponse = $afterResponse;
        $this->handlers = $handlers;
    }

    /**
     * @inheritDoc
     */
    public function methods(): array
    {
        return [
            WP_REST_Server::READABLE,
            WP_REST_Server::CREATABLE,
        ];
    }

    public function callback(WP_REST_Request $request): array
    {
        $json = $request->get_json_params();
        $payload = $this->payloadFactory->fromArray($json);

        // PayPal POS redelivers until it gets a 200 in time.
        if (!$this->processedMessages->claim($payload->messageId())) {
            $this->logger->info(
                sprintf(
                    'Skipping duplicate webhook message %s (%s).',
                    $payload->messageId(),
                    $payload->eventName()
                )
            );

            return ['status' => 200];
        }

        $this->afterResponse->defer(
            function () use ($payload): void {
                $this->runHandlers($payload);
            }
        );

        return ['status' => 200];
    }

    private function runHandlers(Payload $payload): void
    {
        $failed = false;
        foreach ($this->handlers as $handler) {
            try {
                if (!$handler->accepts($payload)) {
                    continue;
                }

                $handler->handle($payload);
            } catch (Throwable $throwable) {
                $this->logException($throwable, $this->logger);
                $failed = true;
            }
        }

        // Kept claimed: a retry would reapply the variants that succeeded.
        if ($failed) {
            $this->logger->error(
                sprintf(
                    'Dropped webhook message %s (%s) after a handler failed.',
                    $payload->messageId(),
                    $payload->eventName()
                )
            );
        }
    }
}
