<?php

declare(strict_types=1);

use MonkeryTestCase\BrainMonkeyWpTestCase;
use Nyholm\Psr7\Uri;
use Psr\Log\LoggerInterface;
use Syde\PayPal\PointOfSale\PhpSdk\API\Webhooks\Entity\Webhook;
use Syde\PayPal\PointOfSale\PhpSdk\API\Webhooks\Subscriptions;
use Syde\PayPal\PointOfSale\PhpSdk\Exception\ZettleRestException;
use Syde\PayPal\PointOfSale\Webhooks\WebhookDeletion;

class WebhookDeletionTest extends BrainMonkeyWpTestCase
{
    private const LOCAL_DESTINATION = 'https://example.local/webhook';

    private $subscriptions;
    private $logger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->subscriptions = Mockery::mock(Subscriptions::class);
        $this->logger = Mockery::mock(LoggerInterface::class)->shouldIgnoreMissing();
    }

    private function createTestee(bool $canManageWebhooks = true): WebhookDeletion
    {
        return new WebhookDeletion(
            self::LOCAL_DESTINATION,
            $this->subscriptions,
            $this->logger,
            static fn(): bool => $canManageWebhooks
        );
    }

    private function remote(string $uuid, string $destination = self::LOCAL_DESTINATION): Webhook
    {
        $remote = Mockery::mock(Webhook::class);
        $remote->allows('uuid')->andReturn($uuid);
        $remote->allows('destination')->andReturn(new Uri($destination));

        return $remote;
    }

    /**
     * GIVEN several remote subscriptions pointing at this site
     * WHEN the deletion is executed
     * THEN every one of them is deleted
     */
    public function testDeletesAllSubscriptionsAtLocalDestination(): void
    {
        $this->subscriptions->allows('list')->andReturn([$this->remote('a'), $this->remote('b')]);
        $this->subscriptions->expects('delete')->once()->with('a');
        $this->subscriptions->expects('delete')->once()->with('b');

        $this->createTestee()->execute();
    }

    /**
     * GIVEN remote subscriptions that point at another site
     * WHEN the deletion is executed
     * THEN only the subscription at the local destination is deleted
     */
    public function testKeepsSubscriptionsWithOtherDestination(): void
    {
        $this->subscriptions->allows('list')->andReturn([
            $this->remote('other', 'https://other.example/webhook'),
            $this->remote('mine'),
        ]);
        $this->subscriptions->expects('delete')->once()->with('mine');
        $this->subscriptions->expects('delete')->never()->with('other');

        $this->createTestee()->execute();
    }

    /**
     * GIVEN a copied site whose account holds subscriptions only at the original site's URL
     * WHEN the deletion is executed with this site's own listener URL
     * THEN nothing is deleted, so the original site keeps receiving webhooks
     */
    public function testDeletesNothingWhenOnlyAnotherSitesSubscriptionsExist(): void
    {
        $this->subscriptions->allows('list')->andReturn([
            $this->remote('original-1', 'https://original.example/webhook'),
            $this->remote('original-2', 'https://original.example/webhook'),
        ]);
        $this->subscriptions->expects('delete')->never();

        $this->createTestee()->execute();
    }

    /**
     * GIVEN the account is not allowed to manage webhooks
     * WHEN the deletion is executed
     * THEN no subscription is listed or deleted
     */
    public function testDoesNothingWhenWebhooksCannotBeManaged(): void
    {
        $this->subscriptions->expects('list')->never();
        $this->subscriptions->expects('delete')->never();

        $this->createTestee(false)->execute();
    }

    /**
     * GIVEN a subscription at the local destination that the API fails to delete
     * WHEN the deletion is executed
     * THEN the API exception is rethrown
     */
    public function testRethrowsWhenDeleteFails(): void
    {
        $failure = new ZettleRestException('delete boom');
        $this->subscriptions->allows('list')->andReturn([$this->remote('a')]);
        $this->subscriptions->allows('delete')->andThrow($failure);

        $this->expectExceptionObject($failure);

        $this->createTestee()->execute();
    }
}
