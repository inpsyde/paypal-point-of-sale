<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Webhooks;

use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Container\WritableContainerInterface;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\API\Webhooks\Entity\RegisteredWebhook;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\API\Webhooks\Entity\Webhook;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\API\Webhooks\Entity\WebhookFactory;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\API\Webhooks\Entity\ZettleWebhook;

class WebhookStorage implements WebhookStorageInterface
{
    /**
     * A search-replace during a site move or copy rewrites the stored destination URL,
     * but not its hash, so the hash still names the URL the subscription was created for.
     */
    private const DESTINATION_HASH = 'destinationHash';

    private WebhookFactory $webhookFactory;

    private WritableContainerInterface $optionContainer;

    private string $optionKey;

    private array $defaultConfig;

    /**
     * WpOptionWebhookStorage constructor.
     *
     * @param WebhookFactory $webhookFactory
     * @param WritableContainerInterface $optionContainer
     * @param string $optionKey
     * @param array $defaultConfig
     */
    public function __construct(
        WebhookFactory $webhookFactory,
        WritableContainerInterface $optionContainer,
        string $optionKey,
        array $defaultConfig
    ) {

        $this->optionKey = $optionKey;
        $this->optionContainer = $optionContainer;
        $this->webhookFactory = $webhookFactory;
        $this->defaultConfig = $defaultConfig;
    }

    /**
     * @inheritDoc
     */
    public function persist(Webhook $webhook): bool
    {
        $data = [
            'uuid' => $webhook->uuid(),
            'transportName' => ZettleWebhook::TRANSPORT_NAME,
            'eventNames' => $webhook->eventNames(),
            'destination' => (string) $webhook->destination(),
            self::DESTINATION_HASH => md5((string) $webhook->destination()),
            'contactEmail' => $webhook->contactEmail(),
        ];

        if ($webhook instanceof RegisteredWebhook) {
            $data['signingKey'] = $webhook->signingKey();
            $data['status'] = $webhook->status();
        }

        $this->optionContainer->set($this->optionKey, $data);

        return true;
    }

    /**
     * @inheritDoc
     */
    public function fetch(): Webhook
    {
        $config = $this->defaultConfig;
        if ($this->optionContainer->has($this->optionKey)) {
            $config = $this->optionContainer->get($this->optionKey);
        }

        return $this->webhookFactory->fromArray($config);
    }

    public function signingKey(): string
    {
        $signingKey = $this->rawStored()['signingKey'] ?? '';

        return is_string($signingKey) ? $signingKey : '';
    }

    public function isRegisteredForOtherDestination(string $destination): bool
    {
        if ($this->signingKey() === '') {
            return false;
        }

        $stored = $this->rawStored();
        if (is_string($stored[self::DESTINATION_HASH] ?? null)) {
            return $stored[self::DESTINATION_HASH] !== md5($destination);
        }

        // Registered before the hash was stored.
        return ($stored['destination'] ?? '') !== $destination;
    }

    public function addMissingDestinationHash(): void
    {
        $stored = $this->rawStored();
        $storedDestination = $stored['destination'] ?? null;
        if (isset($stored[self::DESTINATION_HASH]) || !is_string($storedDestination)) {
            return;
        }

        $stored[self::DESTINATION_HASH] = md5($storedDestination);
        $this->optionContainer->set($this->optionKey, $stored);
    }

    /**
     * @return bool
     */
    public function clear(): bool
    {
        $this->optionContainer->unset($this->optionKey);

        return true;
    }

    /**
     * Read without the WebhookFactory, which throws on an incomplete entry.
     */
    private function rawStored(): array
    {
        if (!$this->optionContainer->has($this->optionKey)) {
            return [];
        }

        $stored = $this->optionContainer->get($this->optionKey);

        return is_array($stored) ? $stored : [];
    }
}
