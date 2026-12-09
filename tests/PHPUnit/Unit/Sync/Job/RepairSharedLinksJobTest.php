<?php

declare(strict_types=1);

namespace Syde\PayPal\PointOfSale\Tests\Unit\Sync\Job;

use Inpsyde\Queue\Queue\Job\ContextInterface;
use Inpsyde\Queue\Queue\Job\JobRecord;
use Inpsyde\Queue\Queue\Job\JobRepository;
use Inpsyde\Queue\Queue\Job\NullJob;
use Mockery;
use Mockery\MockInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Syde\PayPal\PointOfSale\Container\ArrayContainer;
use Syde\PayPal\PointOfSale\PhpSdk\Exception\IdNotFoundException;
use Syde\PayPal\PointOfSale\PhpSdk\Map\InMemoryMap;
use Syde\PayPal\PointOfSale\PhpSdk\Map\WpdbMap;
use Syde\PayPal\PointOfSale\Sync\Job\ExportProductJob;
use Syde\PayPal\PointOfSale\Sync\Job\RepairSharedLinksJob;
use Syde\PayPal\PointOfSale\Sync\Job\SyncStockJob;
use Syde\PayPal\PointOfSale\Test\MonkeryTestCase;

class RepairSharedLinksJobTest extends MonkeryTestCase
{
    private MockInterface&WpdbMap $productMap;

    private MockInterface&WpdbMap $variantMap;

    private MockInterface&JobRepository $repository;

    private MockInterface&LoggerInterface $logger;

    private MockInterface&ContextInterface $context;

    private bool $isOnboardingCompleted = true;

    /** @var list<int> */
    private array $syncableIds = [];

    /** @var array<int, string> */
    private array $variantUuids = [];

    /** @var list<string> */
    private array $events = [];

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
        $this->context = Mockery::mock(ContextInterface::class);
        $this->logger = Mockery::mock(LoggerInterface::class)->shouldIgnoreMissing();

        $this->productMap = Mockery::mock(WpdbMap::class);
        $this->productMap->allows('deleteRecord')->andReturnUsing(
            function (int $localId, string $remoteId): bool {
                $this->events[] = "delete:product:{$localId}:{$remoteId}";

                return true;
            }
        );

        $this->variantMap = Mockery::mock(WpdbMap::class);
        $this->variantMap->allows('deleteRecord')->andReturnUsing(
            function (int $localId, string $remoteId): bool {
                $this->events[] = "delete:variant:{$localId}:{$remoteId}";

                return true;
            }
        );
        $this->variantMap->allows('remoteId')->andReturnUsing(
            function (int $localId): string {
                return $this->variantUuids[$localId] ?? throw new IdNotFoundException('none');
            }
        );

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
     * WHEN the repair job runs
     * THEN nothing is read, removed or queued
     */
    public function testNothingHappensBeforeOnboardingIsCompleted(): void
    {
        $this->isOnboardingCompleted = false;
        $this->productMap->shouldNotReceive('localIdsSharingRemoteId');
        $this->variantMap->shouldNotReceive('localIdsSharingRemoteId');

        $result = $this->executeJob();

        self::assertTrue($result);
        self::assertSame([], $this->events);
        self::assertSame([], $this->addCalls);
        self::assertFalse($this->setupInfo->has(RepairSharedLinksJob::REPAIRS_KEY));
    }

    /**
     * GIVEN no PayPal POS UUID is shared between products
     * WHEN the repair job runs
     * THEN nothing is queued and nothing is recorded
     */
    public function testNothingIsQueuedWithoutSharedLinks(): void
    {
        $this->givenSharedLinks([], []);

        $result = $this->executeJob();

        self::assertTrue($result);
        self::assertSame([], $this->addCalls);
        self::assertFalse($this->setupInfo->has(RepairSharedLinksJob::REPAIRS_KEY));
    }

    /**
     * GIVEN three simple products that share one PayPal POS product UUID, the first one syncs
     * WHEN the repair job runs
     * THEN the product and variant links of the other two are removed right away
     * AND the others are exported before the first product is exported and stock-synced
     * AND all jobs are added in one call
     */
    public function testSharedProductUuidKeepsFirstSyncableProductAndRelinksTheOthers(): void
    {
        $this->syncableIds = [10, 11, 12];
        $this->variantUuids = [10 => 'var-10', 11 => 'var-11', 12 => 'var-12'];
        $this->givenSharedLinks(['uuid-p' => [10, 11, 12]], []);

        $this->executeJob();

        self::assertSame(
            [
                'delete:product:11:uuid-p',
                'delete:variant:11:var-11',
                'delete:product:12:uuid-p',
                'delete:variant:12:var-12',
            ],
            $this->deletions()
        );
        self::assertSame(
            [
                [ExportProductJob::TYPE, ['productId' => 11]],
                [ExportProductJob::TYPE, ['productId' => 12]],
                [ExportProductJob::TYPE, ['productId' => 10]],
                [SyncStockJob::TYPE, ['productId' => 10, 'frontOffice' => false]],
            ],
            $this->createdJobs
        );
        self::assertSame([$this->createdRecords], $this->addCalls);
    }

    /**
     * GIVEN a shared product UUID whose first product is not syncable but the second one is
     * WHEN the repair job runs
     * THEN the first syncable product keeps the UUID
     * AND the not syncable first product is relinked
     */
    public function testFirstSyncableProductKeepsUuidWhenFirstIsNotSyncable(): void
    {
        $this->syncableIds = [11];
        $this->givenSharedLinks(['uuid-p' => [10, 11, 12]], []);

        $this->executeJob();

        self::assertSame(
            ['delete:product:10:uuid-p', 'delete:product:12:uuid-p'],
            $this->deletions()
        );
        self::assertSame(
            [
                [ExportProductJob::TYPE, ['productId' => 10]],
                [ExportProductJob::TYPE, ['productId' => 12]],
                [ExportProductJob::TYPE, ['productId' => 11]],
                [SyncStockJob::TYPE, ['productId' => 11, 'frontOffice' => false]],
            ],
            $this->createdJobs
        );
        self::assertSame(
            [['kept' => 11, 'relinked' => [10, 12]]],
            $this->setupInfo->get(RepairSharedLinksJob::REPAIRS_KEY)
        );
    }

    /**
     * GIVEN a shared product UUID and none of its products is syncable
     * WHEN the repair job runs
     * THEN the first product keeps the UUID
     */
    public function testFirstProductKeepsUuidWhenNoneIsSyncable(): void
    {
        $this->syncableIds = [];
        $this->givenSharedLinks(['uuid-p' => [10, 11]], []);

        $this->executeJob();

        self::assertSame(['delete:product:11:uuid-p'], $this->deletions());
        self::assertSame(
            [['kept' => 10, 'relinked' => [11]]],
            $this->setupInfo->get(RepairSharedLinksJob::REPAIRS_KEY)
        );
    }

    /**
     * GIVEN a variable product shares its product UUID and has no variant link of its own
     * WHEN the repair job runs
     * THEN only its product link is removed
     * AND the repair is still queued
     */
    public function testVariableProductLosesOnlyItsProductLink(): void
    {
        $this->syncableIds = [10, 11];
        $this->variantUuids = [10 => 'var-10'];
        $this->givenSharedLinks(['uuid-p' => [10, 11]], []);

        $this->executeJob();

        self::assertSame(['delete:product:11:uuid-p'], $this->deletions());
        self::assertCount(1, $this->addCalls);
    }

    /**
     * GIVEN a variant UUID shared by two variations while no product UUID is shared
     * WHEN the repair job runs
     * THEN only the later variant link is removed
     * AND the later variation is exported and stock-synced
     */
    public function testSharedVariantUuidRelinksOnlyTheLaterVariation(): void
    {
        $this->syncableIds = [20, 21];
        $this->givenSharedLinks([], ['uuid-v' => [20, 21]]);

        $this->executeJob();

        self::assertSame(['delete:variant:21:uuid-v'], $this->deletions());
        self::assertSame(
            [
                [ExportProductJob::TYPE, ['productId' => 21]],
                [SyncStockJob::TYPE, ['productId' => 21, 'frontOffice' => false]],
            ],
            $this->createdJobs
        );
        self::assertSame(
            [['kept' => 20, 'relinked' => [21]]],
            $this->setupInfo->get(RepairSharedLinksJob::REPAIRS_KEY)
        );
    }

    /**
     * GIVEN a shared product UUID and a separate shared variant UUID
     * WHEN the repair job runs
     * THEN the product links are removed before the shared variant UUIDs are read
     */
    public function testVariantGroupsAreReadAfterTheProductLinksWereRemoved(): void
    {
        $this->variantUuids = [11 => 'var-11'];
        $this->givenSharedLinks(['uuid-p' => [10, 11]], ['uuid-v' => [20, 21]]);

        $this->executeJob();

        self::assertSame(
            [
                'read:product',
                'delete:product:11:uuid-p',
                'delete:variant:11:var-11',
                'read:variant',
                'delete:variant:21:uuid-v',
            ],
            $this->events
        );
    }

    /**
     * GIVEN a shared product UUID and a separate shared variant UUID
     * WHEN the repair job runs
     * THEN the product group's jobs come before the variant group's jobs in a single add call
     * AND the repaired groups are recorded, product groups first
     */
    public function testProductJobsAreQueuedBeforeVariantJobsAndGroupsAreRecorded(): void
    {
        $this->syncableIds = [10, 11, 20, 21];
        $this->givenSharedLinks(['uuid-p' => [10, 11, 12]], ['uuid-v' => [20, 21]]);

        $this->executeJob();

        self::assertSame(
            [
                [ExportProductJob::TYPE, ['productId' => 11]],
                [ExportProductJob::TYPE, ['productId' => 12]],
                [ExportProductJob::TYPE, ['productId' => 10]],
                [SyncStockJob::TYPE, ['productId' => 10, 'frontOffice' => false]],
                [ExportProductJob::TYPE, ['productId' => 21]],
                [SyncStockJob::TYPE, ['productId' => 21, 'frontOffice' => false]],
            ],
            $this->createdJobs
        );
        self::assertCount(1, $this->addCalls);
        self::assertSame($this->createdRecords, $this->addCalls[0]);
        self::assertSame(
            [
                ['kept' => 10, 'relinked' => [11, 12]],
                ['kept' => 20, 'relinked' => [21]],
            ],
            $this->setupInfo->get(RepairSharedLinksJob::REPAIRS_KEY)
        );
    }

    /**
     * GIVEN an earlier repair was already recorded
     * WHEN the repair job runs again and finds a group
     * THEN its group is appended after the recorded ones
     */
    public function testRepairedGroupsAreAppendedToRecordedOnes(): void
    {
        $this->setupInfo->set(RepairSharedLinksJob::REPAIRS_KEY, [['kept' => 5, 'relinked' => [6]]]);
        $this->syncableIds = [10];
        $this->givenSharedLinks(['uuid-p' => [10, 11]], []);

        $this->executeJob();

        self::assertSame(
            [
                ['kept' => 5, 'relinked' => [6]],
                ['kept' => 10, 'relinked' => [11]],
            ],
            $this->setupInfo->get(RepairSharedLinksJob::REPAIRS_KEY)
        );
    }

    /**
     * GIVEN the plugin was updated
     * WHEN the migration callback runs
     * THEN exactly one repair job without arguments is added to the queue
     */
    public function testMigrationQueuesOneRepairJob(): void
    {
        $services = $this->services();
        $record = Mockery::mock(JobRecord::class);
        $created = [];
        $container = Mockery::mock(ContainerInterface::class);
        $container->allows('get')->with('inpsyde.queue.create-job-record')->andReturn(
            static function (string $type, array $args) use ($record, &$created): JobRecord {
                $created[] = [$type, $args];

                return $record;
            }
        );
        $container->allows('get')->with('inpsyde.queue.repository')->andReturn($this->repository);

        $services['paypal-pos.sync.repair-shared-links']($container)();

        self::assertSame([[RepairSharedLinksJob::TYPE, []]], $created);
        self::assertSame([[$record]], $this->addCalls);
    }

    /**
     * GIVEN the id map services are not database maps
     * WHEN the repair job is built
     * THEN it is a null job
     * AND no other service is resolved (the container rejects every other service ID)
     */
    public function testJobFactoryReturnsNullJobForNonDatabaseMaps(): void
    {
        $services = $this->services();
        $container = Mockery::mock(ContainerInterface::class);
        $container->allows('get')->with('paypal-pos.sdk.id-map.product')->andReturn(new InMemoryMap());
        $container->allows('get')->with('paypal-pos.sdk.id-map.variant')->andReturn(new InMemoryMap());

        $job = $services['paypal-pos.job.' . RepairSharedLinksJob::TYPE]($container);

        self::assertInstanceOf(NullJob::class, $job);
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

    private function services(): array
    {
        return require dirname(__DIR__, 5) . '/modules.local/paypal-pos-sync/services.php';
    }

    private function repairsFromService(?array $stored): array
    {
        $setupInfo = new ArrayContainer(
            $stored === null ? [] : [RepairSharedLinksJob::REPAIRS_KEY => $stored]
        );
        $container = Mockery::mock(ContainerInterface::class);
        $container->allows('get')->with('paypal-pos.setup-info')->andReturn($setupInfo);

        return $this->services()['paypal-pos.sync.shared-link-repairs']($container);
    }

    /**
     * @param array<string, int[]> $productGroups
     * @param array<string, int[]> $variantGroups
     */
    private function givenSharedLinks(array $productGroups, array $variantGroups): void
    {
        $this->productMap->allows('localIdsSharingRemoteId')->andReturnUsing(
            function () use ($productGroups): array {
                $this->events[] = 'read:product';

                return $productGroups;
            }
        );
        $this->variantMap->allows('localIdsSharingRemoteId')->andReturnUsing(
            function () use ($variantGroups): array {
                $this->events[] = 'read:variant';

                return $variantGroups;
            }
        );
    }

    /**
     * @return list<string>
     */
    private function deletions(): array
    {
        return array_values(
            array_filter(
                $this->events,
                static fn (string $event): bool => str_starts_with($event, 'delete:')
            )
        );
    }

    private function executeJob(): bool
    {
        $createJob = function (string $type, array $args): JobRecord {
            $record = Mockery::mock(JobRecord::class);
            $this->createdJobs[] = [$type, $args];
            $this->createdRecords[] = $record;

            return $record;
        };

        $job = new RepairSharedLinksJob(
            $this->productMap,
            $this->variantMap,
            fn (int $id): bool => in_array($id, $this->syncableIds, true),
            $createJob,
            $this->setupInfo,
            $this->isOnboardingCompleted
        );

        return $job->execute($this->context, $this->repository, $this->logger);
    }
}
