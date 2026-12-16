<?php
declare(strict_types=1);

use Inpsyde\Queue\Queue\Job\Context;
use Syde\PayPal\PointOfSale\PhpSdk\API\Inventory\Locations;
use Syde\PayPal\PointOfSale\PhpSdk\DAL\Entity\Location\Location;
use Syde\PayPal\PointOfSale\PhpSdk\DAL\Entity\Location\Type\LocationType;
use Syde\PayPal\PointOfSale\PhpSdk\API\Webhooks\Entity\Payload;
use Syde\PayPal\PointOfSale\PhpSdk\API\Webhooks\Entity\ZettlePayload;
use Syde\PayPal\PointOfSale\PhpSdk\Exception\AmbiguousIdException;
use Syde\PayPal\PointOfSale\PhpSdk\Map\OneToManyMapInterface;
use Syde\PayPal\PointOfSale\Webhooks\EventName;
use Syde\PayPal\PointOfSale\Webhooks\Handler\InventoryBalanceChangedHandler;
use Syde\PayPal\PointOfSale\Webhooks\Job\InventoryBalanceChangedJob;
use MonkeryTestCase\BrainMonkeyWpTestCase;
use Psr\Log\LoggerInterface;
use function Brain\Monkey\Functions\when;

class InventoryBalanceChangedHandlerTest extends BrainMonkeyWpTestCase
{
    private $inventoryBalanceChanged;

    private $variantIdMap;

    private $integrationUuid = 'our-plugin-123';

    private $logger;

    private $locations;

    private const STORE_UUID = 'store-location-uuid';

    private const OTHER_UUID = 'other-location-uuid';

    private $orgId = 'org123';
    private $msgId = 'msg123';

    private $sut;

    protected function setUp(): void
    {
        parent::setUp();

        $this->inventoryBalanceChanged = Mockery::mock(InventoryBalanceChangedJob::class);
        $this->variantIdMap = Mockery::mock(OneToManyMapInterface::class);

        $this->logger = Mockery::mock(LoggerInterface::class)->shouldIgnoreMissing();

        $this->locations = Mockery::mock(Locations::class);
        $this->locations->allows('all')->andReturn(['STORE' => $this->storeLocation()]);
        $this->locations->allows('refetch')->andReturn(['STORE' => $this->storeLocation()]);

        $this->sut = $this->createSut($this->logger, $this->locations);

        when('get_current_blog_id')->justReturn(1);
    }

    private function storeLocation(string $uuid = self::STORE_UUID): Location
    {
        return new Location(
            $uuid,
            LocationType::store(),
            'Store',
            null,
            true
        );
    }

    private function createSut($logger, $locations): InventoryBalanceChangedHandler
    {
        return new InventoryBalanceChangedHandler(
            $this->inventoryBalanceChanged,
            $logger,
            $this->variantIdMap,
            $locations,
            $this->integrationUuid
        );
    }

    private function balance(string $variantUuid, $balance, ?string $locationUuid = self::STORE_UUID): array
    {
        $entry = [
            'organizationUuid' => $this->orgId,
            'productUuid' => 'p-' . $variantUuid,
            'variantUuid' => $variantUuid,
            'balance' => $balance,
        ];

        if ($locationUuid !== null) {
            $entry['locationUuid'] = $locationUuid;
        }

        return $entry;
    }

    private function payload(array $before, array $after): Payload
    {
        return new ZettlePayload(
            EventName::INVENTORY_BALANCE_CHANGED,
            $this->orgId,
            $this->msgId,
            [
                'balanceBefore' => $before,
                'balanceAfter' => $after,
            ]
        );
    }

    private function captureExecutedChanges(array &$changes, int $times): void
    {
        $this->inventoryBalanceChanged->expects('execute')->times($times)->andReturnUsing(
            static function (Context $context) use (&$changes) {
                $changes[$context->args()->localId] = $context->args()->change;

                return true;
            }
        );
    }

    /**
     * @dataProvider acceptsTestData
     */
    public function testAccepts(Payload $payload, bool $expectedResult)
    {
        self::assertEquals($expectedResult, $this->sut->accepts($payload));
    }

    public function testHandle()
    {
        $payload = new ZettlePayload(
            EventName::INVENTORY_BALANCE_CHANGED,
            $this->orgId,
            $this->msgId,
            [
                'balanceBefore' => [
                    [
                        'locationUuid' => self::STORE_UUID,
                        'variantUuid' => 'v1',
                        'balance' => 10,
                    ],
                    [
                        'locationUuid' => self::STORE_UUID,
                        'variantUuid' => 'v2',
                        'balance' => 15,
                    ],
                    [
                        'locationUuid' => self::STORE_UUID,
                        'variantUuid' => 'v3',
                        'balance' => 20,
                    ],
                ],
                'balanceAfter' => [
                    [
                        'locationUuid' => self::STORE_UUID,
                        'variantUuid' => 'v3',
                        'balance' => 19,
                    ],
                    [
                        'locationUuid' => self::STORE_UUID,
                        'variantUuid' => 'v2',
                        'balance' => 15,
                    ],
                    [
                        'locationUuid' => self::STORE_UUID,
                        'variantUuid' => 'v1',
                        'balance' => 12,
                    ],
                ],
            ]
        );

        $this->variantIdMap->expects('localId')->with('v1')->andReturn(100);
        $this->variantIdMap->expects('localId')->with('v2')->andReturn(101);
        $this->variantIdMap->expects('localId')->with('v3')->andReturn(102);

        $changes = [];

        $this->inventoryBalanceChanged->expects('execute')->times(3)->andReturnUsing(function (
            Context $context
        ) use (&$changes) {
            $changes[$context->args()->localId] = $context->args()->change;

            return true;
        });

        $this->sut->handle($payload);

        ksort($changes);
        self::assertEquals(
            [
                100 => 2,
                101 => 0,
                102 => -1,
            ],
            $changes
        );
    }

    /**
     * GIVEN a stock change for a PayPal POS variant that several WooCommerce products are linked to
     * WHEN the webhook is handled
     * THEN no WooCommerce stock is changed
     */
    public function testHandleSkipsVariantLinkedToSeveralProducts(): void
    {
        $this->variantIdMap->allows('localId')->with('shared')->andThrow(new AmbiguousIdException('shared'));
        $this->inventoryBalanceChanged->shouldNotReceive('execute');

        $this->sut->handle(
            $this->payload([$this->balance('shared', '10')], [$this->balance('shared', '12')])
        );

        $this->addToAssertionCount(1);
    }

    /**
     * GIVEN a webhook with one ambiguous variant and one uniquely linked variant
     * WHEN the webhook is handled
     * THEN only the uniquely linked variant gets its stock changed
     */
    public function testHandleStillUpdatesUniqueVariantNextToAmbiguousOne(): void
    {
        $this->variantIdMap->allows('localId')->with('shared')->andThrow(new AmbiguousIdException('shared'));
        $this->variantIdMap->allows('localId')->with('unique')->andReturn(200);

        $changes = [];
        $this->captureExecutedChanges($changes, 1);

        $this->sut->handle(
            $this->payload(
                [$this->balance('shared', '10'), $this->balance('unique', '5')],
                [$this->balance('shared', '12'), $this->balance('unique', '3')]
            )
        );

        self::assertSame([200 => -2], $changes);
    }

    /**
     * GIVEN a variant stocked in the STORE location and in another location
     * WHEN the STORE stock drops by one, whatever the order of the entries
     * THEN the stock change applied locally is -1
     *
     * @dataProvider variantInTwoLocationsProvider
     */
    public function testHandleUsesOnlyStoreBalanceWhenVariantIsInTwoLocations(
        array $before,
        array $after
    ): void {

        $this->variantIdMap->allows('localId')->with('v1')->andReturn(100);

        $changes = [];
        $this->captureExecutedChanges($changes, 1);

        $this->sut->handle($this->payload($before, $after));

        self::assertSame([100 => -1], $changes);
    }

    public function variantInTwoLocationsProvider(): array
    {
        $balance = function (string $location, $amount): array {
            return $this->balance('v1', $amount, $location);
        };

        return [
            'store entry listed first' => [
                [$balance(self::STORE_UUID, '10'), $balance(self::OTHER_UUID, '0')],
                [$balance(self::STORE_UUID, '9'), $balance(self::OTHER_UUID, '0')],
            ],
            'store entry listed last' => [
                [$balance(self::OTHER_UUID, '0'), $balance(self::STORE_UUID, '10')],
                [$balance(self::OTHER_UUID, '0'), $balance(self::STORE_UUID, '9')],
            ],
        ];
    }

    /**
     * GIVEN a variant whose stock changes only in a location other than STORE
     * WHEN the balance change is handled
     * THEN the local stock change is 0, not the other location's change
     */
    public function testHandleIgnoresStockChangeInOtherLocation(): void
    {
        $this->variantIdMap->allows('localId')->with('v1')->andReturn(100);

        $changes = [];
        $this->captureExecutedChanges($changes, 1);

        $this->sut->handle(
            $this->payload(
                [$this->balance('v1', '10'), $this->balance('v1', '0', self::OTHER_UUID)],
                [$this->balance('v1', '10'), $this->balance('v1', '3', self::OTHER_UUID)]
            )
        );

        self::assertSame([100 => 0], $changes);
    }

    /**
     * GIVEN a shop with only the STORE location and balances sent as strings
     * WHEN the balance change is handled
     * THEN the local stock change is the numeric difference
     */
    public function testHandleComputesChangeFromStringBalances(): void
    {
        $this->variantIdMap->allows('localId')->with('v1')->andReturn(100);

        $changes = [];
        $this->captureExecutedChanges($changes, 1);

        $this->sut->handle(
            $this->payload([$this->balance('v1', '10')], [$this->balance('v1', '9')])
        );

        self::assertSame([100 => -1], $changes);
    }

    /**
     * GIVEN balance entries that name no location
     * WHEN the balance change is handled
     * THEN they are applied like STORE entries
     * AND the local stock change is the difference between the balances
     */
    public function testHandleAppliesBalancesWithoutLocationUuidAsStoreBalances(): void
    {
        $this->variantIdMap->allows('localId')->with('v1')->andReturn(100);

        $changes = [];
        $this->captureExecutedChanges($changes, 1);

        $this->sut->handle(
            $this->payload(
                [$this->balance('v1', '10', null)],
                [$this->balance('v1', '9', null)]
            )
        );

        self::assertSame([100 => -1], $changes);
    }

    /**
     * GIVEN balance entries whose location UUID is not a string
     * WHEN the balance change is handled
     * THEN no stock change is executed
     * AND a warning is logged
     */
    public function testHandleSkipsBalancesWithMalformedLocationUuid(): void
    {
        $malformed = function (int $balance): array {
            $entry = $this->balance('v1', (string) $balance);
            $entry['locationUuid'] = 123;

            return $entry;
        };

        $logger = Mockery::mock(LoggerInterface::class)->shouldIgnoreMissing();
        $logger->expects('warning')->atLeast()->once();
        $this->variantIdMap->allows('localId')->andReturn(100);
        $this->inventoryBalanceChanged->expects('execute')->never();

        $sut = $this->createSut($logger, $this->locations);
        $sut->handle($this->payload([$malformed(10)], [$malformed(9)]));
    }

    /**
     * GIVEN balances in a location other than STORE
     * WHEN the balance change is handled
     * THEN the ignored location is logged as info
     * AND no stock change is executed
     */
    public function testHandleLogsIgnoredLocation(): void
    {
        $logger = Mockery::mock(LoggerInterface::class)->shouldIgnoreMissing();
        $logger->expects('info')->atLeast()->once();
        $this->inventoryBalanceChanged->expects('execute')->never();

        $sut = $this->createSut($logger, $this->locations);
        $sut->handle(
            $this->payload(
                [$this->balance('v1', '10', self::OTHER_UUID)],
                [$this->balance('v1', '9', self::OTHER_UUID)]
            )
        );
    }

    /**
     * GIVEN the STORE location cannot be resolved
     * WHEN the balance change is handled
     * THEN no stock change is executed
     * AND a warning is logged
     */
    public function testHandleDoesNothingWhenStoreLocationIsMissing(): void
    {
        $locations = Mockery::mock(Locations::class);
        $locations->allows('all')->andReturn([]);

        $logger = Mockery::mock(LoggerInterface::class)->shouldIgnoreMissing();
        $logger->expects('warning')->atLeast()->once();
        $this->inventoryBalanceChanged->expects('execute')->never();

        $sut = $this->createSut($logger, $locations);
        $sut->handle(
            $this->payload([$this->balance('v1', '10')], [$this->balance('v1', '9')])
        );
    }

    /**
     * GIVEN a cached STORE location while all balances name a new default STORE location
     * WHEN the balance change is handled
     * THEN the locations are refetched and the change is applied for the new STORE location
     * AND the change of the default STORE location is logged as info
     */
    public function testHandleAppliesChangeWhenRefetchedStoreLocationDiffers(): void
    {
        $locations = Mockery::mock(Locations::class);
        $locations->allows('all')->andReturn(['STORE' => $this->storeLocation()]);
        $locations->expects('refetch')->once()->andReturn(['STORE' => $this->storeLocation(self::OTHER_UUID)]);

        $messages = [];
        $logger = Mockery::mock(LoggerInterface::class)->shouldIgnoreMissing();
        $logger->allows('info')->andReturnUsing(static function ($message) use (&$messages): void {
            $messages[] = $message;
        });

        $this->variantIdMap->allows('localId')->with('v1')->andReturn(100);
        $changes = [];
        $this->captureExecutedChanges($changes, 1);

        $sut = $this->createSut($logger, $locations);
        $sut->handle(
            $this->payload(
                [$this->balance('v1', '10', self::OTHER_UUID)],
                [$this->balance('v1', '7', self::OTHER_UUID)]
            )
        );

        self::assertSame([100 => -3], $changes);
        self::assertContains(
            sprintf(
                'The default PayPal Point of Sale STORE location changed from %s to %s.',
                self::STORE_UUID,
                self::OTHER_UUID
            ),
            $messages
        );
    }

    /**
     * GIVEN balances that name a location other than the STORE location
     * WHEN the refetched STORE location is the same as the cached one, or missing
     * THEN no stock change is executed
     *
     * @dataProvider refetchWithoutNewStoreLocationProvider
     */
    public function testHandleAppliesNothingWhenRefetchFindsNoNewStoreLocation(array $refetched): void
    {
        $locations = Mockery::mock(Locations::class);
        $locations->allows('all')->andReturn(['STORE' => $this->storeLocation()]);
        $locations->expects('refetch')->once()->andReturn($refetched);

        $this->inventoryBalanceChanged->expects('execute')->never();

        $sut = $this->createSut($this->logger, $locations);
        $sut->handle(
            $this->payload(
                [$this->balance('v1', '10', self::OTHER_UUID)],
                [$this->balance('v1', '9', self::OTHER_UUID)]
            )
        );
    }

    public function refetchWithoutNewStoreLocationProvider(): array
    {
        return [
            'refetch returns the same STORE location' => [['STORE' => $this->storeLocation()]],
            'refetch returns no STORE location' => [[]],
        ];
    }

    /**
     * GIVEN a cached STORE location that matches an entry of the payload
     * WHEN the balance change is handled
     * THEN the locations are not refetched
     * AND the change is applied
     */
    public function testHandleDoesNotRefetchWhenCachedStoreLocationMatches(): void
    {
        $locations = Mockery::mock(Locations::class);
        $locations->allows('all')->andReturn(['STORE' => $this->storeLocation()]);
        $locations->expects('refetch')->never();

        $this->variantIdMap->allows('localId')->with('v1')->andReturn(100);
        $changes = [];
        $this->captureExecutedChanges($changes, 1);

        $sut = $this->createSut($this->logger, $locations);
        $sut->handle($this->payload([$this->balance('v1', '10')], [$this->balance('v1', '9')]));

        self::assertSame([100 => -1], $changes);
    }

    /**
     * GIVEN balance entries that name no location
     * WHEN the balance change is handled
     * THEN the locations are not refetched
     * AND the change is applied
     */
    public function testHandleDoesNotRefetchWhenBalancesNameNoLocation(): void
    {
        $locations = Mockery::mock(Locations::class);
        $locations->allows('all')->andReturn(['STORE' => $this->storeLocation()]);
        $locations->expects('refetch')->never();

        $this->variantIdMap->allows('localId')->with('v1')->andReturn(100);
        $changes = [];
        $this->captureExecutedChanges($changes, 1);

        $sut = $this->createSut($this->logger, $locations);
        $sut->handle($this->payload([$this->balance('v1', '10', null)], [$this->balance('v1', '9', null)]));

        self::assertSame([100 => -1], $changes);
    }

    public function acceptsTestData()
    {
        yield [
            new ZettlePayload(
                EventName::INVENTORY_BALANCE_CHANGED,
                $this->orgId,
                $this->msgId,
                []
            ),
            true
        ];
        yield 'has externalUuid' => [
            new ZettlePayload(
                EventName::INVENTORY_BALANCE_CHANGED,
                $this->orgId,
                $this->msgId,
                ['externalUuid' => 'abc123']
            ),
            true
        ];
        yield 'wrong event' => [
            new ZettlePayload(
                'another-event',
                $this->orgId,
                $this->msgId,
                []
            ),
            false
        ];
        yield 'caused by us' => [
            new ZettlePayload(
                EventName::INVENTORY_BALANCE_CHANGED,
                $this->orgId,
                $this->msgId,
                ['externalUuid' => $this->integrationUuid]
            ),
            false
        ];
    }
}
