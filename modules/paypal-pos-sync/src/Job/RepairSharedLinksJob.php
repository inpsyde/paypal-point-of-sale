<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Sync\Job;

use Syde\Vendor\Zettle\Inpsyde\Queue\Queue\Job\ContextInterface;
use Syde\Vendor\Zettle\Inpsyde\Queue\Queue\Job\Job;
use Syde\Vendor\Zettle\Inpsyde\Queue\Queue\Job\JobRecord;
use Syde\Vendor\Zettle\Inpsyde\Queue\Queue\Job\JobRepository;
use Syde\Vendor\Zettle\Psr\Log\LoggerInterface;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Container\WritableContainerInterface;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\Exception\IdNotFoundException;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\Map\WpdbMap;

/**
 * Relinks products whose PayPal POS product or variant UUID is linked to more than one WooCommerce product.
 * One product keeps it, the others get their own.
 * If the queue drops one of its exports as a duplicate of a pending export, the pending export still runs
 * after the links are removed: this job removes them before it queues anything, and the queue runs jobs in order.
 */
class RepairSharedLinksJob implements Job
{
    public const TYPE = 'repair-shared-links';

    public const REPAIRS_KEY = 'shared_link_repairs';

    private WpdbMap $productMap;

    private WpdbMap $variantMap;

    /**
     * @var callable(int): bool
     */
    private $isSyncable;

    /**
     * @var callable(string, array): JobRecord
     */
    private $createJob;

    private WritableContainerInterface $setupInfo;

    private bool $isOnboardingCompleted;

    public function __construct(
        WpdbMap $productMap,
        WpdbMap $variantMap,
        callable $isSyncable,
        callable $createJob,
        WritableContainerInterface $setupInfo,
        bool $isOnboardingCompleted
    ) {

        $this->productMap = $productMap;
        $this->variantMap = $variantMap;
        $this->isSyncable = $isSyncable;
        $this->createJob = $createJob;
        $this->setupInfo = $setupInfo;
        $this->isOnboardingCompleted = $isOnboardingCompleted;
    }

    public function isUnique(): bool
    {
        return true;
    }

    public function type(): string
    {
        return self::TYPE;
    }

    public function execute(
        ContextInterface $context,
        JobRepository $repository,
        LoggerInterface $logger
    ): bool {

        if (!$this->isOnboardingCompleted) {
            return true;
        }

        $jobs = [];
        $repairGroups = [];

        foreach ($this->productMap->localIdsSharingRemoteId() as $uuid => $localIds) {
            $keptId = $this->keptId($localIds);
            $relinkedIds = array_values(array_diff($localIds, [$keptId]));
            foreach ($relinkedIds as $localId) {
                $this->productMap->deleteRecord($localId, $uuid);
                $this->unlinkSimpleProductVariant($localId);
            }
            $jobs = [...$jobs, ...$this->productJobs($keptId, $relinkedIds)];
            $this->logRepair($logger, 'product', $uuid, $keptId, $relinkedIds);
            $repairGroups[] = ['kept' => $keptId, 'relinked' => $relinkedIds];
        }

        // Read after the product groups, so the variant links removed there are no longer listed.
        foreach ($this->variantMap->localIdsSharingRemoteId() as $uuid => $localIds) {
            $keptId = $this->keptId($localIds);
            $relinkedIds = array_values(array_diff($localIds, [$keptId]));
            foreach ($relinkedIds as $localId) {
                $this->variantMap->deleteRecord($localId, $uuid);
            }
            $jobs = [...$jobs, ...$this->variantJobs($relinkedIds)];
            $this->logRepair($logger, 'variant', $uuid, $keptId, $relinkedIds);
            $repairGroups[] = ['kept' => $keptId, 'relinked' => $relinkedIds];
        }

        if ($jobs !== []) {
            $repository->add(...$jobs);
            $this->recordRepairs($repairGroups);
        }

        return true;
    }

    /**
     * The kept product keeps the shared PayPal POS product and its stock, so it should be one that still syncs.
     *
     * @param int[] $localIds
     */
    private function keptId(array $localIds): int
    {
        foreach ($localIds as $localId) {
            if (($this->isSyncable)($localId)) {
                return $localId;
            }
        }

        return $localIds[0];
    }

    /**
     * A simple product's single variant is linked under the product ID. A variable product has no
     * variant link under its own ID, and its variations keep theirs.
     */
    private function unlinkSimpleProductVariant(int $productId): void
    {
        try {
            $this->variantMap->deleteRecord($productId, $this->variantMap->remoteId($productId));
        } catch (IdNotFoundException $exception) {
        }
    }

    /**
     * Keeps the repaired products for the status report.
     *
     * @param array<array{kept: int, relinked: int[]}> $repairs
     */
    private function recordRepairs(array $repairs): void
    {
        $recorded = $this->setupInfo->has(self::REPAIRS_KEY)
            ? (array) $this->setupInfo->get(self::REPAIRS_KEY)
            : [];

        $this->setupInfo->set(self::REPAIRS_KEY, [...$recorded, ...$repairs]);
    }

    /**
     * @param int[] $relinkedIds
     *
     * @return JobRecord[]
     */
    private function productJobs(int $keptId, array $relinkedIds): array
    {
        $jobs = [];
        foreach ($relinkedIds as $localId) {
            $jobs[] = ($this->createJob)(ExportProductJob::TYPE, ['productId' => $localId]);
        }

        // The other products overwrote the kept product's data and stock.
        $jobs[] = ($this->createJob)(ExportProductJob::TYPE, ['productId' => $keptId]);
        $jobs[] = ($this->createJob)(SyncStockJob::TYPE, ['productId' => $keptId, 'frontOffice' => false]);

        return $jobs;
    }

    /**
     * @param int[] $relinkedIds
     *
     * @return JobRecord[]
     */
    private function variantJobs(array $relinkedIds): array
    {
        $jobs = [];
        foreach ($relinkedIds as $localId) {
            // The export only updates the existing product and queues no stock sync, so queue it here.
            $jobs[] = ($this->createJob)(ExportProductJob::TYPE, ['productId' => $localId]);
            $jobs[] = ($this->createJob)(SyncStockJob::TYPE, ['productId' => $localId, 'frontOffice' => false]);
        }

        return $jobs;
    }

    /**
     * @param int[] $relinkedIds
     */
    private function logRepair(
        LoggerInterface $logger,
        string $entity,
        string $uuid,
        int $keptId,
        array $relinkedIds
    ): void {

        $logger->warning(
            sprintf(
                'PayPal Point of Sale %s %s was linked to the WooCommerce products %s. Product %d '
                . 'keeps it, the others get their own. Check the stock of all of them by hand.',
                $entity,
                $uuid,
                implode(', ', [$keptId, ...$relinkedIds]),
                $keptId
            )
        );
    }
}
