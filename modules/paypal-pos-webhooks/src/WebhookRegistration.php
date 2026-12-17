<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Webhooks;

use Syde\Vendor\Zettle\Psr\Log\LoggerInterface;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\API\Webhooks\Entity\RegisteredWebhook;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\API\Webhooks\Entity\Webhook;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\API\Webhooks\Subscriptions;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\Exception\WebhookException;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\Exception\ZettleRestException;

class WebhookRegistration
{
    private Webhook $webhook;

    private Subscriptions $subscriptions;

    private WebhookStorageInterface $storage;

    private LoggerInterface $logger;

    public function __construct(
        Webhook $webhook,
        Subscriptions $subscriptions,
        WebhookStorageInterface $storage,
        LoggerInterface $logger
    ) {

        $this->webhook = $webhook;
        $this->subscriptions = $subscriptions;
        $this->storage = $storage;
        $this->logger = $logger;
    }

    /**
     * Reuses the subscription for this site's URL: Pusher refuses a second one with the same
     * destination and events, and lists each subscription with its signing key.
     * Any other subscription for this URL is deleted: its key is not stored, so its deliveries
     * would be rejected, and an unusable one would make creating a new subscription fail.
     *
     * @throws ZettleRestException
     * @throws WebhookException
     */
    public function execute(): void
    {
        try {
            $subscriptionsForThisSite = $this->subscriptionsForThisSite();
        } catch (ZettleRestException | WebhookException $exception) {
            $this->logger->warning($exception->getMessage());

            throw $exception;
        }

        $reusable = $this->firstRegistered($subscriptionsForThisSite);
        if ($reusable instanceof RegisteredWebhook) {
            $this->storage->persist($reusable);
            $this->deleteAllExcept($subscriptionsForThisSite, $reusable);
            $this->updateEventNames($reusable);

            return;
        }

        $this->deleteAllExcept($subscriptionsForThisSite, null);

        try {
            $subscription = $this->subscriptions->create($this->webhook);
        } catch (ZettleRestException | WebhookException $exception) {
            // No usable subscription points to this site, so the stored key is stale. Clearing it
            // makes the site report as unregistered until a create succeeds.
            $this->storage->clear();
            $this->logger->warning($exception->getMessage());

            throw $exception;
        }

        $this->storage->persist($subscription);
    }

    /**
     * @return Webhook[]
     *
     * @throws ZettleRestException
     * @throws WebhookException
     */
    private function subscriptionsForThisSite(): array
    {
        $destination = (string) $this->webhook->destination();

        return array_filter(
            $this->subscriptions->list(),
            static function (Webhook $subscription) use ($destination): bool {
                return (string) $subscription->destination() === $destination;
            }
        );
    }

    /**
     * A reused subscription may lack events a new release handles.
     *
     * @throws ZettleRestException
     * @throws WebhookException
     */
    private function updateEventNames(RegisteredWebhook $subscription): void
    {
        $registeredEventNames = $subscription->eventNames();
        $configuredEventNames = $this->webhook->eventNames();
        sort($registeredEventNames);
        sort($configuredEventNames);
        if ($registeredEventNames === $configuredEventNames) {
            return;
        }

        try {
            $subscription->changeEventNames($this->webhook->eventNames());
            $this->subscriptions->update($subscription);
            // The update response has no body and may not keep the signing key, so re-read the subscription.
            $refreshed = $this->firstRegistered($this->subscriptionsForThisSite());
        } catch (ZettleRestException | WebhookException $exception) {
            $this->logger->warning($exception->getMessage());

            throw $exception;
        }

        if ($refreshed instanceof RegisteredWebhook) {
            $this->storage->persist($refreshed);
        }
    }

    /**
     * @param Webhook[] $subscriptions
     */
    private function firstRegistered(array $subscriptions): ?RegisteredWebhook
    {
        foreach ($subscriptions as $subscription) {
            if ($subscription instanceof RegisteredWebhook) {
                return $subscription;
            }
        }

        return null;
    }

    /**
     * A failed delete is logged and skipped, so it does not stop the others.
     *
     * @param Webhook[] $subscriptions
     */
    private function deleteAllExcept(array $subscriptions, ?Webhook $kept): void
    {
        foreach ($subscriptions as $subscription) {
            if ($subscription === $kept) {
                continue;
            }

            try {
                $this->subscriptions->delete($subscription->uuid());
            } catch (ZettleRestException $exception) {
                $this->logger->warning($exception->getMessage());
            }
        }
    }
}
