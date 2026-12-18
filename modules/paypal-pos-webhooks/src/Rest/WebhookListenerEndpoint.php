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

    private RequestFinisher $requestFinisher;

    /**
     * @var WebhookHandler[]
     */
    private array $handlers;

    private static bool $shutDownCalled = false;

    public function __construct(
        LoggerInterface $logger,
        PayloadFactory $payloadFactory,
        ProcessedWebhookMessages $processedMessages,
        RequestFinisher $requestFinisher,
        WebhookHandler ...$handlers
    ) {

        $this->logger = $logger;
        $this->payloadFactory = $payloadFactory;
        $this->processedMessages = $processedMessages;
        $this->requestFinisher = $requestFinisher;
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

    /**
     * @inheritDoc
     *
     * phpcs:disable Generic.Metrics.NestingLevel.TooHigh
     */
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

        $this->registerShutdownHook($payload);

        return ['status' => 200];
    }

    /**
     * @param Payload $payload
     */
    public function registerShutdownHook(Payload $payload): void
    {
        /**
         * We need to signal 200 or Pusher will start to think the webhook is failing.
         * Hook into shutdown to postpone the actual processing until after the response is sent.
         */
        add_action(
            'shutdown',
            function () use ($payload): void {
                if (self::$shutDownCalled) {
                    return;
                }

                $this->requestFinisher->finishRequest();
                $this->handle($payload);

                self::$shutDownCalled = true;
            },
            -100
        );
    }

    private function handle(Payload $payload): void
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

        if ($failed) {
            $this->processedMessages->release($payload->messageId());
        }
    }
}
