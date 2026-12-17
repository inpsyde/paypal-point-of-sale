<?php

declare(strict_types=1);

use MonkeryTestCase\BrainMonkeyWpTestCase;
use Nyholm\Psr7\Uri;
use Psr\Log\LoggerInterface;
use Syde\PayPal\PointOfSale\PhpSdk\API\Webhooks\Entity\RegisteredZettleWebhook;
use Syde\PayPal\PointOfSale\PhpSdk\API\Webhooks\Entity\ZettleWebhook;
use Syde\PayPal\PointOfSale\PhpSdk\API\Webhooks\Subscriptions;
use Syde\PayPal\PointOfSale\PhpSdk\Exception\WebhookException;
use Syde\PayPal\PointOfSale\PhpSdk\Exception\ZettleRestException;
use Syde\PayPal\PointOfSale\Webhooks\WebhookRegistration;
use Syde\PayPal\PointOfSale\Webhooks\WebhookStorageInterface;

class WebhookRegistrationTest extends BrainMonkeyWpTestCase
{
    private const LOCAL_DESTINATION = 'https://example.local/webhook';
    private const EVENTS = ['InventoryBalanceChanged', 'ProductUpdated'];

    private $subscriptions;
    private $storage;
    private $logger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->subscriptions = Mockery::mock(Subscriptions::class);
        $this->storage = Mockery::mock(WebhookStorageInterface::class);
        $this->logger = Mockery::mock(LoggerInterface::class)->shouldIgnoreMissing();
    }

    private function localWebhook(): ZettleWebhook
    {
        return new ZettleWebhook('', self::EVENTS, new Uri(self::LOCAL_DESTINATION), 'shop@example.com');
    }

    private function registered(
        string $uuid,
        string $destination = self::LOCAL_DESTINATION,
        array $events = self::EVENTS
    ): RegisteredZettleWebhook {
        return new RegisteredZettleWebhook(
            $uuid,
            $events,
            new Uri($destination),
            'shop@example.com',
            'ACTIVE',
            'key-' . $uuid
        );
    }

    private function createTestee(): WebhookRegistration
    {
        return new WebhookRegistration(
            $this->localWebhook(),
            $this->subscriptions,
            $this->storage,
            $this->logger
        );
    }

    /**
     * GIVEN a working subscription already exists for this site's URL
     * WHEN the registration is executed
     * THEN that subscription is persisted
     * AND no new subscription is created and none is deleted
     */
    public function testPersistsExistingSubscriptionWithoutCreatingNewOne(): void
    {
        $existing = $this->registered('existing');
        $this->subscriptions->allows('list')->andReturn([$existing]);
        $this->subscriptions->expects('create')->never();
        $this->subscriptions->expects('delete')->never();
        $this->storage->expects('persist')->once()->with($existing)->andReturn(true);

        $this->createTestee()->execute();
    }

    /**
     * GIVEN the account only holds subscriptions for other sites
     * WHEN the registration is executed
     * THEN a new subscription is created and persisted
     * AND the other sites' subscriptions are neither persisted nor deleted
     */
    public function testCreatesSubscriptionWhenOnlyOtherUrlsAreSubscribed(): void
    {
        $created = $this->registered('created');
        $this->subscriptions->allows('list')->andReturn([
            $this->registered('other', 'https://other.example/webhook'),
        ]);
        $this->subscriptions->expects('create')->once()->andReturn($created)->ordered();
        $this->subscriptions->expects('delete')->never();
        $this->storage->expects('persist')->once()->with($created)->andReturn(true)->ordered();

        $this->createTestee()->execute();
    }

    /**
     * GIVEN the account holds no subscription at all
     * WHEN the registration is executed
     * THEN a new subscription is created and persisted
     */
    public function testCreatesSubscriptionWhenNoneExists(): void
    {
        $created = $this->registered('created');
        $this->subscriptions->allows('list')->andReturn([]);
        $this->subscriptions->expects('create')->once()->andReturn($created);
        $this->storage->expects('persist')->once()->with($created)->andReturn(true);

        $this->createTestee()->execute();
    }

    /**
     * GIVEN the only entry at this site's URL has no signing key
     * WHEN the registration is executed
     * THEN that entry is not reused but deleted
     * AND a new subscription is created afterwards and persisted
     */
    public function testDoesNotReuseEntryWithoutSigningKey(): void
    {
        $created = $this->registered('created');
        $unsigned = new ZettleWebhook('unsigned', self::EVENTS, new Uri(self::LOCAL_DESTINATION), 'shop@example.com');
        $this->subscriptions->allows('list')->andReturn([$unsigned]);
        $this->subscriptions->expects('delete')->once()->with('unsigned')->ordered();
        $this->subscriptions->expects('create')->once()->andReturn($created)->ordered();
        $this->storage->expects('persist')->once()->with($created)->andReturn(true);

        $this->createTestee()->execute();
    }

    /**
     * GIVEN several subscriptions where only the second one points at this site
     * WHEN the registration is executed
     * THEN the one at this site's URL is persisted
     */
    public function testPicksSubscriptionAtThisSitesUrlAmongSeveral(): void
    {
        $mine = $this->registered('mine');
        $this->subscriptions->allows('list')->andReturn([
            $this->registered('other', 'https://other.example/webhook'),
            $mine,
        ]);
        $this->subscriptions->expects('create')->never();
        $this->storage->expects('persist')->once()->with($mine)->andReturn(true);

        $this->createTestee()->execute();
    }

    /**
     * GIVEN two working subscriptions exist for this site's URL
     * WHEN the registration is executed
     * THEN the first one is persisted
     * AND only afterwards the second one is deleted
     * AND no new subscription is created
     */
    public function testKeepsFirstRegisteredSubscriptionAndDeletesDuplicate(): void
    {
        $first = $this->registered('first');
        $second = $this->registered('second');
        $this->subscriptions->allows('list')->andReturn([$first, $second]);
        $this->storage->expects('persist')->once()->with($first)->andReturn(true)->ordered();
        $this->subscriptions->expects('delete')->once()->with('second')->ordered();
        $this->subscriptions->expects('create')->never();

        $this->createTestee()->execute();
    }

    /**
     * GIVEN subscriptions exist at this site's URL and at other sites' URLs
     * WHEN the registration is executed
     * THEN only subscriptions at this site's URL are deleted
     */
    public function testNeverDeletesSubscriptionsOfOtherUrls(): void
    {
        $mine = $this->registered('mine');
        $this->subscriptions->allows('list')->andReturn([
            $this->registered('other', 'https://other.example/webhook'),
            $mine,
            $this->registered('mine-duplicate'),
        ]);
        $this->subscriptions->expects('delete')->once()->with('mine-duplicate');
        $this->storage->expects('persist')->once()->with($mine)->andReturn(true);

        $this->createTestee()->execute();
    }

    /**
     * GIVEN a working subscription and two duplicates at this site's URL
     * AND the API fails to delete the first duplicate
     * WHEN the registration is executed
     * THEN the kept subscription is still persisted
     * AND the second duplicate is still deleted
     * AND no exception is thrown
     */
    public function testSkipsFailedDuplicateDeletionOnReusePath(): void
    {
        $kept = $this->registered('kept');
        $this->subscriptions->allows('list')->andReturn([
            $kept,
            $this->registered('dup-1'),
            $this->registered('dup-2'),
        ]);
        $this->storage->expects('persist')->once()->with($kept)->andReturn(true);
        $this->subscriptions->expects('delete')->once()->with('dup-1')
            ->andThrow(new ZettleRestException('delete boom'));
        $this->subscriptions->expects('delete')->once()->with('dup-2');
        $this->subscriptions->expects('create')->never();
        $this->storage->expects('clear')->never();

        $this->createTestee()->execute();
    }

    /**
     * GIVEN two unusable entries at this site's URL and the API fails to delete the first
     * WHEN the registration is executed
     * THEN the second entry is still deleted
     * AND a new subscription is still created and persisted
     * AND no exception is thrown
     */
    public function testSkipsFailedDeletionAndStillCreatesSubscription(): void
    {
        $created = $this->registered('created');
        $this->subscriptions->allows('list')->andReturn([
            new ZettleWebhook('unsigned-1', self::EVENTS, new Uri(self::LOCAL_DESTINATION), 'shop@example.com'),
            new ZettleWebhook('unsigned-2', self::EVENTS, new Uri(self::LOCAL_DESTINATION), 'shop@example.com'),
        ]);
        $this->subscriptions->expects('delete')->once()->with('unsigned-1')
            ->andThrow(new ZettleRestException('delete boom'));
        $this->subscriptions->expects('delete')->once()->with('unsigned-2');
        $this->subscriptions->expects('create')->once()->andReturn($created);
        $this->storage->expects('persist')->once()->with($created)->andReturn(true);

        $this->createTestee()->execute();
    }

    /**
     * GIVEN the API rejects the creation of the subscription
     * WHEN the registration is executed
     * THEN the exception is rethrown
     * AND the stored registration is cleared
     * AND nothing is persisted
     *
     * @dataProvider failureProvider
     */
    public function testClearsStoredRegistrationAndRethrowsCreationFailure(Throwable $failure): void
    {
        $this->subscriptions->allows('list')->andReturn([]);
        $this->subscriptions->allows('create')->andThrow($failure);
        $this->storage->expects('clear')->once()->andReturn(true);
        $this->storage->expects('persist')->never();

        $this->expectExceptionObject($failure);

        $this->createTestee()->execute();
    }

    /**
     * GIVEN the API fails to list the subscriptions
     * WHEN the registration is executed
     * THEN the exception is rethrown
     * AND no subscription is created and nothing is persisted
     * AND the stored registration is kept
     *
     * @dataProvider failureProvider
     */
    public function testRethrowsListFailureWithoutCreatingOrPersisting(Throwable $failure): void
    {
        $this->subscriptions->allows('list')->andThrow($failure);
        $this->subscriptions->expects('create')->never();
        $this->subscriptions->expects('delete')->never();
        $this->storage->expects('persist')->never();
        $this->storage->expects('clear')->never();

        $this->expectExceptionObject($failure);

        $this->createTestee()->execute();
    }

    /**
     * GIVEN a reused subscription that lacks an event the configured webhook has
     * AND PayPal POS lists the subscription with a new signing key after the update
     * WHEN the registration is executed
     * THEN the subscription is updated with the configured events
     * AND the subscription as listed after the update is persisted last, with its new key
     */
    public function testUpdatesReusedSubscriptionEventsAndPersistsRelistedSubscription(): void
    {
        $outdated = $this->registered('existing', self::LOCAL_DESTINATION, ['ProductUpdated']);
        $relisted = new RegisteredZettleWebhook(
            'existing',
            self::EVENTS,
            new Uri(self::LOCAL_DESTINATION),
            'shop@example.com',
            'ACTIVE',
            'key-after-update'
        );
        $this->subscriptions->expects('list')->twice()->andReturn([$outdated], [$relisted]);
        $this->storage->expects('persist')->once()->with($outdated)->andReturn(true)->ordered();
        $this->subscriptions->expects('update')
            ->once()
            ->with(Mockery::on(static function ($subscription): bool {
                $events = $subscription->eventNames();
                sort($events);

                return $events === self::EVENTS;
            }))
            ->ordered();
        $this->storage->expects('persist')->once()->with($relisted)->andReturn(true)->ordered();
        $this->subscriptions->expects('create')->never();

        $this->createTestee()->execute();
    }

    /**
     * GIVEN a reused subscription with the configured events in a different order
     * WHEN the registration is executed
     * THEN the subscription is not updated
     * AND the subscriptions are listed only once and only the reused one is persisted
     */
    public function testLeavesReusedSubscriptionAloneWhenEventsDifferOnlyInOrder(): void
    {
        $existing = $this->registered('existing', self::LOCAL_DESTINATION, array_reverse(self::EVENTS));
        $this->subscriptions->expects('list')->once()->andReturn([$existing]);
        $this->subscriptions->expects('update')->never();
        $this->storage->expects('persist')->once()->with($existing)->andReturn(true);

        $this->createTestee()->execute();
    }

    /**
     * GIVEN a reused subscription that lacks configured events
     * AND the API fails to update it
     * WHEN the registration is executed
     * THEN the exception is rethrown
     * AND only the reused subscription with its old key was persisted
     *
     * @dataProvider failureProvider
     */
    public function testRethrowsUpdateFailureAfterPersistingReusedSubscription(Throwable $failure): void
    {
        $outdated = $this->registered('existing', self::LOCAL_DESTINATION, ['ProductUpdated']);
        $this->subscriptions->expects('list')->once()->andReturn([$outdated]);
        $this->subscriptions->expects('update')->once()->andThrow($failure);
        $this->storage->expects('persist')->once()->with($outdated)->andReturn(true);

        $this->expectExceptionObject($failure);

        $this->createTestee()->execute();
    }

    /**
     * GIVEN a reused subscription that lacks configured events
     * AND the update succeeds but listing the subscriptions afterwards fails
     * WHEN the registration is executed
     * THEN the exception is rethrown
     * AND only the reused subscription with its old key was persisted
     *
     * @dataProvider failureProvider
     */
    public function testRethrowsRelistFailureAfterPersistingReusedSubscription(Throwable $failure): void
    {
        $outdated = $this->registered('existing', self::LOCAL_DESTINATION, ['ProductUpdated']);
        $this->subscriptions->expects('list')->twice()->andReturnUsing(
            static fn () => [$outdated],
            static function () use ($failure): void {
                throw $failure;
            }
        );
        $this->subscriptions->expects('update')->once();
        $this->storage->expects('persist')->once()->with($outdated)->andReturn(true);

        $this->expectExceptionObject($failure);

        $this->createTestee()->execute();
    }

    /**
     * GIVEN a reused subscription that lacks configured events
     * AND no registered subscription at this site's URL is listed after the update
     * WHEN the registration is executed
     * THEN only the reused subscription is persisted
     * AND no exception is thrown
     */
    public function testPersistsNothingMoreWhenNoSubscriptionIsListedAfterUpdate(): void
    {
        $outdated = $this->registered('existing', self::LOCAL_DESTINATION, ['ProductUpdated']);
        $this->subscriptions->expects('list')->twice()->andReturn([$outdated], [
            $this->registered('other', 'https://other.example/webhook'),
        ]);
        $this->subscriptions->expects('update')->once();
        $this->storage->expects('persist')->once()->with($outdated)->andReturn(true);

        $this->createTestee()->execute();
    }

    /**
     * GIVEN no subscription exists for this site's URL
     * WHEN the registration is executed
     * THEN a new subscription is created with the configured events and persisted
     * AND no update is made
     */
    public function testDoesNotUpdateNewlyCreatedSubscription(): void
    {
        $created = $this->registered('created');
        $this->subscriptions->expects('list')->once()->andReturn([]);
        $this->subscriptions->expects('create')->once()->andReturn($created);
        $this->subscriptions->expects('update')->never();
        $this->storage->expects('persist')->once()->with($created)->andReturn(true);

        $this->createTestee()->execute();
    }

    public function failureProvider(): array
    {
        return [
            'rest error' => [new ZettleRestException('rest boom')],
            'webhook error' => [new WebhookException('webhook boom')],
        ];
    }
}
