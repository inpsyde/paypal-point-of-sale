<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\OrderSync\Handler;

use Syde\Vendor\Zettle\Psr\Log\LoggerInterface;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\OrderSync\Job\CreateOrderJob;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\API\Webhooks\Entity\Payload;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Webhooks\EventName;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Webhooks\Handler\WebhookHandler;

class PurchaseCreatedHandler implements WebhookHandler
{
    /**
     * @var callable
     */
    private $enqueueJob;

    private LoggerInterface $logger;

    private bool $enabled;

    public function __construct(callable $enqueueJob, LoggerInterface $logger, bool $enabled)
    {
        $this->enqueueJob = $enqueueJob;
        $this->logger = $logger;
        $this->enabled = $enabled;
    }

    public function accepts(Payload $payload): bool
    {
        return $this->enabled && $payload->eventName() === EventName::PURCHASE_CREATED;
    }

    public function handle(Payload $payload): void
    {
        $data = $payload->payload();
        // The webhook sends `purchaseUuid`, the REST API `purchaseUUID`.
        $uuid = (string) ($data['purchaseUuid'] ?? $data['purchaseUUID'] ?? $data['uuid'] ?? '');
        if ($uuid === '') {
            $this->logger->warning(sprintf('Ignoring %s event without a purchase UUID', EventName::PURCHASE_CREATED));

            return;
        }

        ($this->enqueueJob)(CreateOrderJob::TYPE, ['purchaseUuid' => $uuid]);
        $this->logger->info(sprintf('Queued order creation for purchase %s', $uuid));

        $this->dispatchQueue();
    }

    /**
     * Runs the queue now instead of on the next visit: webhooks have no admin session for the
     * loopback runner, and the queue's cron event is always scheduled.
     */
    private function dispatchQueue(): void
    {
        if (defined('Syde\Vendor\Zettle\DISABLE_WP_CRON') && DISABLE_WP_CRON) {
            return;
        }

        if (function_exists('spawn_cron')) {
            spawn_cron();
        }
    }
}
