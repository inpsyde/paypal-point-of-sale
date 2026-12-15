<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Webhooks;

use Syde\Vendor\Zettle\Psr\Log\LoggerInterface;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\API\Webhooks\Entity\Webhook;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\API\Webhooks\Subscriptions;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\Exception\WebhookException;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\Exception\ZettleRestException;

/**
 * Unsubscribes our webhooks.
 */
class WebhookDeletion
{
    private string $listenerUrl;

    private Subscriptions $subscriptions;

    private LoggerInterface $logger;

    /**
     * @var callable
     */
    private $canManageWebhooks;

    public function __construct(
        string $listenerUrl,
        Subscriptions $subscriptions,
        LoggerInterface $logger,
        callable $canManageWebhooks
    ) {

        $this->subscriptions = $subscriptions;
        $this->listenerUrl = $listenerUrl;
        $this->logger = $logger;
        $this->canManageWebhooks = $canManageWebhooks;
    }

    /**
     * Execute Deletion of registered Webhooks for the current website.
     *
     * Match on the current listener URL, not the destination stored on the webhook: a copied database keeps the original site's destination.
     *
     * @throws WebhookException|ZettleRestException
     */
    public function execute(): void
    {
        if (!($this->canManageWebhooks)()) {
            return;
        }

        /**
         * Fetch all existing Webhooks and filter out ones that do not point to our installation.
         */
        $list = $this->subscriptions->list();

        /**
         * Filter webhooks via destination, only use matching webhooks for current destination
         */
        $webhooks = array_filter(
            $list,
            function (Webhook $remote): bool {
                return (string) $remote->destination() === $this->listenerUrl;
            }
        );

        foreach ($webhooks as $webhook) {
            assert($webhook instanceof Webhook);

            try {
                $this->subscriptions->delete((string) $webhook->uuid());
            } catch (ZettleRestException $exception) {
                $this->logger->error($exception->getMessage());

                throw $exception;
            }
        }
    }
}
