<?php

declare(strict_types=1);

namespace Syde\PayPal\PointOfSale\Sync\Migration;

use Inpsyde\Queue\Queue\Job\JobRecord;
use Inpsyde\Queue\Queue\Job\JobRepository;
use Psr\Log\LoggerInterface;
use Syde\PayPal\PointOfSale\Container\WritableContainerInterface;
use Syde\PayPal\PointOfSale\PhpSdk\Map\WpdbMap;
use Syde\PayPal\PointOfSale\Sync\Job\ExportProductJob;
use Syde\PayPal\PointOfSale\Sync\Job\SyncStockJob;
use Syde\PayPal\PointOfSale\Sync\Job\UnlinkProductJob;
use Syde\PayPal\PointOfSale\Sync\Job\UnlinkVariantJob;

/**
 * Relinks products whose PayPal POS product or variant UUID is linked to more than one WooCommerce product.
 * The first linked product keeps it, the others get their own.
 * It runs on plugins_loaded, before WooCommerce products can be loaded, so it only queues jobs.
 */
class RepairSharedLinks
{
    public const REPAIRS_KEY = 'shared_link_repairs';

    private WpdbMap $productMap;

    private WpdbMap $variantMap;

    /**
     * @var callable(string, array): JobRecord
     */
    private $createJob;

    private JobRepository $jobRepository;

    private LoggerInterface $logger;

    private WritableContainerInterface $setupInfo;

    private bool $isOnboardingCompleted;

    public function __construct(
        WpdbMap $productMap,
        WpdbMap $variantMap,
        callable $createJob,
        JobRepository $jobRepository,
        LoggerInterface $logger,
        WritableContainerInterface $setupInfo,
        bool $isOnboardingCompleted
    ) {

        $this->productMap = $productMap;
        $this->variantMap = $variantMap;
        $this->createJob = $createJob;
        $this->jobRepository = $jobRepository;
        $this->logger = $logger;
        $this->setupInfo = $setupInfo;
        $this->isOnboardingCompleted = $isOnboardingCompleted;
    }

    public function __invoke(): void
    {
        if (!$this->isOnboardingCompleted) {
            return;
        }

        $jobs = [];
        $allRelinkedIds = [];
        $repairGroups = [];

        foreach ($this->productMap->localIdsSharingRemoteId() as $uuid => $localIds) {
            $keptId = $localIds[0];
            $otherIds = array_slice($localIds, 1);
            $jobs = [...$jobs, ...$this->productJobs($keptId, $otherIds)];
            $allRelinkedIds = [...$allRelinkedIds, ...$otherIds];
            $this->logRepair('product', $uuid, $keptId, $otherIds);
            $repairGroups[] = ['kept' => $keptId, 'relinked' => $otherIds];
        }

        foreach ($this->variantMap->localIdsSharingRemoteId() as $uuid => $localIds) {
            $unrelinkedIds = array_values(array_diff($localIds, $allRelinkedIds));
            if (count($unrelinkedIds) < 2) {
                continue;
            }
            $keptId = $unrelinkedIds[0];
            $otherIds = array_slice($unrelinkedIds, 1);
            $jobs = [...$jobs, ...$this->variantJobs($otherIds)];
            $this->logRepair('variant', $uuid, $keptId, $otherIds);
            $repairGroups[] = ['kept' => $keptId, 'relinked' => $otherIds];
        }

        if ($jobs !== []) {
            $this->jobRepository->add(...$jobs);
            $this->recordRepairs($repairGroups);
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

        // Running again before the queue has run finds the same groups, so drop the duplicates.
        $this->setupInfo->set(
            self::REPAIRS_KEY,
            array_values(array_unique([...$recorded, ...$repairs], SORT_REGULAR))
        );
    }

    /**
     * @param int[] $otherIds
     *
     * @return JobRecord[]
     */
    private function productJobs(int $keptId, array $otherIds): array
    {
        $jobs = [];
        foreach ($otherIds as $localId) {
            // UnlinkProductJob doesn't remove the variant row of a deleted product, so unlink it too.
            $jobs[] = ($this->createJob)(UnlinkProductJob::TYPE, ['localId' => $localId]);
            $jobs[] = ($this->createJob)(UnlinkVariantJob::TYPE, ['variationId' => $localId]);
            $jobs[] = ($this->createJob)(ExportProductJob::TYPE, ['productId' => $localId]);
        }

        // The other products overwrote the kept product's data and stock.
        $jobs[] = ($this->createJob)(ExportProductJob::TYPE, ['productId' => $keptId]);
        $jobs[] = ($this->createJob)(SyncStockJob::TYPE, ['productId' => $keptId, 'frontOffice' => false]);

        return $jobs;
    }

    /**
     * @param int[] $otherIds
     *
     * @return JobRecord[]
     */
    private function variantJobs(array $otherIds): array
    {
        $jobs = [];
        foreach ($otherIds as $localId) {
            // The export only updates the existing product and queues no stock sync, so queue it here.
            $jobs[] = ($this->createJob)(UnlinkVariantJob::TYPE, ['variationId' => $localId]);
            $jobs[] = ($this->createJob)(ExportProductJob::TYPE, ['productId' => $localId]);
            $jobs[] = ($this->createJob)(SyncStockJob::TYPE, ['productId' => $localId, 'frontOffice' => false]);
        }

        return $jobs;
    }

    /**
     * @param int[] $otherIds
     */
    private function logRepair(string $entity, string $uuid, int $keptId, array $otherIds): void
    {
        $this->logger->warning(
            sprintf(
                'PayPal Point of Sale %s %s was linked to the WooCommerce products %s. Product %d '
                . 'keeps it, the others get their own. Check the stock of all of them by hand.',
                $entity,
                $uuid,
                implode(', ', [$keptId, ...$otherIds]),
                $keptId
            )
        );
    }
}
