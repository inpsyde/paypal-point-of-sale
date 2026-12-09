<?php

declare(strict_types=1);

namespace Syde\PayPal\PointOfSale\Tests\Unit\Sync;

use Inpsyde\Queue\Queue\Job\JobRecord;
use Inpsyde\Queue\Queue\Job\JobRepository;
use Mockery;
use Mockery\MockInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Syde\PayPal\PointOfSale\Container\ArrayContainer;
use Syde\PayPal\PointOfSale\PhpSdk\Map\InMemoryMap;
use Syde\PayPal\PointOfSale\PhpSdk\Map\WpdbMap;
use Syde\PayPal\PointOfSale\Sync\Job\ExportProductJob;
use Syde\PayPal\PointOfSale\Sync\Job\SyncStockJob;
use Syde\PayPal\PointOfSale\Sync\Job\UnlinkProductJob;
use Syde\PayPal\PointOfSale\Sync\Job\UnlinkVariantJob;
use Syde\PayPal\PointOfSale\Sync\Migration\RepairSharedLinks;
use Syde\PayPal\PointOfSale\Test\MonkeryTestCase;

class RepairSharedLinksTest extends MonkeryTestCase
{
    private MockInterface&WpdbMap $productMap;

    private MockInterface&WpdbMap $variantMap;

    private MockInterface&JobRepository $repository;

    private MockInterface&LoggerInterface $logger;

    private bool $isOnboardingCompleted = true;

    /** @var list<array{0: string, 1: array}> */
    private array $createdJobs = [];

    /** @var list<JobRecord> */
    private array $createdRecords = [];

    /** @var list<list<JobRecord>> */
    private array $addCalls = [];

    private ArrayContainer $setupInfo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setupInfo = new ArrayContainer([]);

        $this->productMap = Mockery::mock(WpdbMap::class);
        $this->variantMap = Mockery::mock(WpdbMap::class);
        $this->logger = Mockery::mock(LoggerInterface::class)->shouldIgnoreMissing();
        $this->repository = Mockery::mock(JobRepository::class);
        $this->repository->allows('add')->andReturnUsing(
            function (JobRecord ...$records): bool {
                $this->addCalls[] = $records;

                return true;
            }
        );
    }

    /**
     * GIVEN the onboarding is not completed
     * WHEN the repair runs
     * THEN nothing is queued
     */
    public function testNothingIsQueuedBeforeOnboardingIsCompleted(): void
    {
        $this->isOnboardingCompleted = false;
        $this->productMap->shouldNotReceive('localIdsSharingRemoteId');
        $this->variantMap->shouldNotReceive('localIdsSharingRemoteId');

        $this->repair();

        self::assertSame([], $this->addCalls);
        self::assertFalse($this->setupInfo->has(RepairSharedLinks::REPAIRS_KEY));
    }

    /**
     * GIVEN no PayPal POS UUID is shared between products
     * WHEN the repair runs
     * THEN nothing is queued
     */
    public function testNothingIsQueuedWithoutSharedLinks(): void
    {
        $this->productMap->allows('localIdsSharingRemoteId')->andReturn([]);
        $this->variantMap->allows('localIdsSharingRemoteId')->andReturn([]);

        $this->repair();

        self::assertSame([], $this->addCalls);
        self::assertFalse($this->setupInfo->has(RepairSharedLinks::REPAIRS_KEY));
    }

    /**
     * GIVEN three products that share one PayPal POS product UUID
     * WHEN the repair runs
     * THEN the later products are unlinked and exported again, one after the other
     * AND the first product is exported and its stock synced
     * AND all jobs are added in one call
     */
    public function testSharedProductUuidKeepsFirstProductAndRelinksTheOthers(): void
    {
        $this->productMap->allows('localIdsSharingRemoteId')->andReturn(['uuid-p' => [10, 11, 12]]);
        $this->variantMap->allows('localIdsSharingRemoteId')->andReturn([]);

        $this->repair();

        self::assertSame(
            [
                [UnlinkProductJob::TYPE, ['localId' => 11]],
                [UnlinkVariantJob::TYPE, ['variationId' => 11]],
                [ExportProductJob::TYPE, ['productId' => 11]],
                [UnlinkProductJob::TYPE, ['localId' => 12]],
                [UnlinkVariantJob::TYPE, ['variationId' => 12]],
                [ExportProductJob::TYPE, ['productId' => 12]],
                [ExportProductJob::TYPE, ['productId' => 10]],
                [SyncStockJob::TYPE, ['productId' => 10, 'frontOffice' => false]],
            ],
            $this->createdJobs
        );
        self::assertSame([$this->createdRecords], $this->addCalls);
    }

    /**
     * GIVEN simple products whose product link and variant link are shared by the same products
     * WHEN the repair runs
     * THEN the variant group adds no jobs beyond those of the product group
     */
    public function testVariantGroupOfAlreadyRelinkedProductsAddsNoJobs(): void
    {
        $this->productMap->allows('localIdsSharingRemoteId')->andReturn(['u' => [10, 11]]);
        $this->variantMap->allows('localIdsSharingRemoteId')->andReturn(['u' => [10, 11]]);

        $this->repair();

        self::assertSame(
            [
                [UnlinkProductJob::TYPE, ['localId' => 11]],
                [UnlinkVariantJob::TYPE, ['variationId' => 11]],
                [ExportProductJob::TYPE, ['productId' => 11]],
                [ExportProductJob::TYPE, ['productId' => 10]],
                [SyncStockJob::TYPE, ['productId' => 10, 'frontOffice' => false]],
            ],
            $this->createdJobs
        );
    }

    /**
     * GIVEN a variant UUID shared by two variations while no product UUID is shared
     * WHEN the repair runs
     * THEN only the later variation is unlinked, exported and stock-synced
     */
    public function testSharedVariantUuidRelinksOnlyTheLaterVariation(): void
    {
        $this->productMap->allows('localIdsSharingRemoteId')->andReturn([]);
        $this->variantMap->allows('localIdsSharingRemoteId')->andReturn(['uuid-v' => [20, 21]]);

        $this->repair();

        self::assertSame(
            [
                [UnlinkVariantJob::TYPE, ['variationId' => 21]],
                [ExportProductJob::TYPE, ['productId' => 21]],
                [SyncStockJob::TYPE, ['productId' => 21, 'frontOffice' => false]],
            ],
            $this->createdJobs
        );
        self::assertSame([$this->createdRecords], $this->addCalls);
    }

    /**
     * GIVEN a shared product UUID and a separate shared variant UUID
     * WHEN the repair runs
     * THEN the product group's jobs come before the variant group's jobs in a single add call
     */
    public function testProductGroupsAreQueuedBeforeVariantGroups(): void
    {
        $this->productMap->allows('localIdsSharingRemoteId')->andReturn(['uuid-p' => [10, 11]]);
        $this->variantMap->allows('localIdsSharingRemoteId')->andReturn(['uuid-v' => [20, 21]]);

        $this->repair();

        self::assertSame(
            [
                [UnlinkProductJob::TYPE, ['localId' => 11]],
                [UnlinkVariantJob::TYPE, ['variationId' => 11]],
                [ExportProductJob::TYPE, ['productId' => 11]],
                [ExportProductJob::TYPE, ['productId' => 10]],
                [SyncStockJob::TYPE, ['productId' => 10, 'frontOffice' => false]],
                [UnlinkVariantJob::TYPE, ['variationId' => 21]],
                [ExportProductJob::TYPE, ['productId' => 21]],
                [SyncStockJob::TYPE, ['productId' => 21, 'frontOffice' => false]],
            ],
            $this->createdJobs
        );
        self::assertCount(1, $this->addCalls);
        self::assertSame($this->createdRecords, $this->addCalls[0]);
    }

    /**
     * GIVEN a shared product UUID and a variant-only shared UUID
     * WHEN the repair runs
     * THEN the repaired groups are stored for the status report, product groups first
     */
    public function testRepairedGroupsAreRecorded(): void
    {
        $this->productMap->allows('localIdsSharingRemoteId')->andReturn(['uuid-p' => [10, 11, 12]]);
        $this->variantMap->allows('localIdsSharingRemoteId')->andReturn(['uuid-v' => [20, 21]]);

        $this->repair();

        self::assertSame(
            [
                ['kept' => 10, 'relinked' => [11, 12]],
                ['kept' => 20, 'relinked' => [21]],
            ],
            $this->setupInfo->get(RepairSharedLinks::REPAIRS_KEY)
        );
    }

    /**
     * GIVEN an earlier repair was already recorded
     * WHEN another repair runs
     * THEN its groups are appended after the recorded ones
     */
    public function testRepairedGroupsAreAppendedToRecordedOnes(): void
    {
        $this->setupInfo->set(RepairSharedLinks::REPAIRS_KEY, [['kept' => 5, 'relinked' => [6]]]);
        $this->productMap->allows('localIdsSharingRemoteId')->andReturn(['uuid-p' => [10, 11]]);
        $this->variantMap->allows('localIdsSharingRemoteId')->andReturn([]);

        $this->repair();

        self::assertSame(
            [
                ['kept' => 5, 'relinked' => [6]],
                ['kept' => 10, 'relinked' => [11]],
            ],
            $this->setupInfo->get(RepairSharedLinks::REPAIRS_KEY)
        );
    }

    /**
     * GIVEN the same group was already recorded
     * WHEN the repair finds it again
     * THEN the group is stored once
     */
    public function testAlreadyRecordedGroupIsNotStoredTwice(): void
    {
        $this->setupInfo->set(RepairSharedLinks::REPAIRS_KEY, [['kept' => 10, 'relinked' => [11]]]);
        $this->productMap->allows('localIdsSharingRemoteId')->andReturn(['uuid-p' => [10, 11]]);
        $this->variantMap->allows('localIdsSharingRemoteId')->andReturn([]);

        $this->repair();

        self::assertSame(
            [['kept' => 10, 'relinked' => [11]]],
            $this->setupInfo->get(RepairSharedLinks::REPAIRS_KEY)
        );
    }

    /**
     * GIVEN the shared-link repairs are stored in the setup info
     * WHEN the repairs service is resolved
     * THEN the entries come back with integer IDs
     */
    public function testRepairsServiceNormalizesStoredEntries(): void
    {
        $stored = [['kept' => '10', 'relinked' => ['11', '12']]];

        self::assertSame(
            [['kept' => 10, 'relinked' => [11, 12]]],
            $this->repairsFromService($stored)
        );
    }

    /**
     * GIVEN no shared-link repair was ever recorded
     * WHEN the repairs service is resolved
     * THEN it returns an empty list
     */
    public function testRepairsServiceReturnsEmptyListWithoutRecords(): void
    {
        self::assertSame([], $this->repairsFromService(null));
    }

    /**
     * GIVEN the stored repairs contain malformed entries
     * WHEN the repairs service is resolved
     * THEN the malformed entries are skipped
     */
    public function testRepairsServiceSkipsMalformedEntries(): void
    {
        $stored = ['x', ['kept' => 1], ['relinked' => [2]], ['kept' => 3, 'relinked' => [4]]];

        self::assertSame(
            [['kept' => 3, 'relinked' => [4]]],
            $this->repairsFromService($stored)
        );
    }

    private function repairsFromService(?array $stored): array
    {
        $services = require dirname(__DIR__, 4) . '/modules.local/paypal-pos-sync/services.php';

        $setupInfo = new ArrayContainer($stored === null ? [] : [RepairSharedLinks::REPAIRS_KEY => $stored]);
        $container = Mockery::mock(ContainerInterface::class);
        $container->allows('get')->with('paypal-pos.setup-info')->andReturn($setupInfo);

        return $services['paypal-pos.sync.shared-link-repairs']($container);
    }

    /**
     * GIVEN the id map services are not database maps
     * WHEN the repair service is built and invoked
     * THEN it does nothing and resolves no queue, logger or onboarding service
     * (the container rejects every other service ID)
     */
    public function testServiceBuildsNoOpRepairForNonDatabaseMaps(): void
    {
        $services = require dirname(__DIR__, 4) . '/modules.local/paypal-pos-sync/services.php';
        $container = Mockery::mock(ContainerInterface::class);
        $container->allows('get')->with('paypal-pos.sdk.id-map.product')->andReturn(new InMemoryMap());
        $container->allows('get')->with('paypal-pos.sdk.id-map.variant')->andReturn(new InMemoryMap());

        $repair = $services['paypal-pos.sync.repair-shared-links']($container);
        $repair();

        self::assertIsCallable($repair);
    }

    private function repair(): void
    {
        $createJob = function (string $type, array $args): JobRecord {
            $record = Mockery::mock(JobRecord::class);
            $this->createdJobs[] = [$type, $args];
            $this->createdRecords[] = $record;

            return $record;
        };

        $repair = new RepairSharedLinks(
            $this->productMap,
            $this->variantMap,
            $createJob,
            $this->repository,
            $this->logger,
            $this->setupInfo,
            $this->isOnboardingCompleted
        );
        $repair();
    }
}
