<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Webhooks;

use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\API\Webhooks\Entity\Webhook;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\Exception\WebhookException;

interface WebhookStorageInterface
{
    /**
     * Persist the Webhook instance
     *
     * @param Webhook $webhook
     *
     * @return bool
     */
    public function persist(Webhook $webhook): bool;

    /**
     * Fetch the Webhook instance from the persistence layer
     *
     * @return Webhook
     *
     * @throws WebhookException
     */
    public function fetch(): Webhook;

    /**
     * The stored signing key, or '' when nothing is registered. Unlike fetch(), it never throws,
     * so admin pages can call it.
     */
    public function signingKey(): string;

    /**
     * Whether the stored registration belongs to another destination than the given one,
     * for example after the site was copied or moved. False when nothing is registered.
     */
    public function isRegisteredForOtherDestination(string $destination): bool;

    /**
     * Adds the destination hash to a registration saved before the hash existed. An existing hash
     * is kept, because a search-replace may have rewritten the stored destination since.
     */
    public function addMissingDestinationHash(): void;

    /**
     *
     * @return bool
     */
    public function clear(): bool;
}
