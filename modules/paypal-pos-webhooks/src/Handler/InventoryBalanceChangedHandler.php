<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Webhooks\Handler;

use Syde\Vendor\Zettle\Inpsyde\Queue\Exception\QueueRuntimeException;
use Syde\Vendor\Zettle\Inpsyde\Queue\Queue\Job\Context;
use Syde\Vendor\Zettle\Inpsyde\Queue\Queue\Job\EphemeralJobRepository;
use Syde\Vendor\Zettle\Psr\Log\LoggerInterface;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\API\Inventory\Locations;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\API\Webhooks\Entity\Payload;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\Exception\AmbiguousIdException;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\Exception\IdNotFoundException;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\Exception\ZettleRestException;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\Map\OneToManyMapInterface;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Webhooks\EventName;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Webhooks\Job\InventoryBalanceChangedJob;

class InventoryBalanceChangedHandler implements WebhookHandler
{
    private InventoryBalanceChangedJob $inventoryBalanceChanged;

    private OneToManyMapInterface $variantIdMap;

    private Locations $locations;

    private string $integrationUuid;

    private LoggerInterface $logger;

    public function __construct(
        InventoryBalanceChangedJob $inventoryBalanceChanged,
        LoggerInterface $logger,
        OneToManyMapInterface $variantIdMap,
        Locations $locations,
        string $integrationUuid
    ) {

        $this->inventoryBalanceChanged = $inventoryBalanceChanged;
        $this->logger = $logger;
        $this->variantIdMap = $variantIdMap;
        $this->locations = $locations;
        $this->integrationUuid = $integrationUuid;
    }

    /**
     * @inheritDoc
     */
    public function accepts(Payload $payload): bool
    {
        if ($payload->eventName() !== EventName::INVENTORY_BALANCE_CHANGED) {
            return false;
        }

        $data = $payload->payload();

        /**
         * Read out the 'externalUuid' property that the inventory client passed with the stock change.
         * If it matches, we know that we ourselves caused this stock change. So to avoid a loop,
         * we can bail here
         */
        if (isset($data['externalUuid']) && $data['externalUuid'] === $this->integrationUuid) {
            $this->logger->info(
                sprintf(
                    'Ignoring %s event since it was triggered from our plugin',
                    EventName::INVENTORY_BALANCE_CHANGED
                )
            );

            return false;
        }

        return true;
    }

    /**
     * @throws QueueRuntimeException
     * @throws ZettleRestException
     * phpcs:disable Syde.Functions.FunctionLength.TooLong
     */
    public function handle(Payload $payload): void
    {
        $storeLocation = $this->locations->all()['STORE'] ?? null;
        if ($storeLocation === null) {
            $this->logger->warning(
                sprintf(
                    'Ignoring %s event: could not resolve the PayPal Point of Sale STORE location.',
                    EventName::INVENTORY_BALANCE_CHANGED
                )
            );

            return;
        }

        $eventPayload = $payload->payload();

        [$storeBalancesBefore, $storeBalancesAfter] = $this->storeBalancesBeforeAndAfter(
            $eventPayload,
            $storeLocation->uuid()
        );

        // No balance of the cached STORE location: the merchant may have changed the default location.
        if ($storeBalancesBefore === [] && $storeBalancesAfter === []) {
            $refetchedStoreLocation = $this->locations->refetch()['STORE'] ?? null;
            if ($refetchedStoreLocation !== null && $refetchedStoreLocation->uuid() !== $storeLocation->uuid()) {
                $this->logger->info(
                    sprintf(
                        'The default PayPal Point of Sale STORE location changed from %s to %s.',
                        $storeLocation->uuid(),
                        $refetchedStoreLocation->uuid()
                    )
                );
                [$storeBalancesBefore, $storeBalancesAfter] = $this->storeBalancesBeforeAndAfter(
                    $eventPayload,
                    $refetchedStoreLocation->uuid()
                );
            }
        }

        if (count($storeBalancesBefore) !== count($storeBalancesAfter)) {
            $this->logger->warning(
                sprintf(
                    'balanceBefore has %d items while balanceAfter has %d items.',
                    count($storeBalancesBefore),
                    count($storeBalancesAfter)
                )
            );
        }

        foreach ($storeBalancesBefore as $variantUuid => $balanceBefore) {
            if (!array_key_exists($variantUuid, $storeBalancesAfter)) {
                $this->logger->warning(
                    sprintf(
                        'variantUuid %s not found in balanceAfter.',
                        $variantUuid
                    )
                );
                continue;
            }
            $balanceAfter = $storeBalancesAfter[$variantUuid];

            try {
                $localId = $this->variantIdMap->localId($variantUuid);
            } catch (AmbiguousIdException $exception) {
                $this->logger->error(
                    sprintf(
                        '%s: skipping the stock change of PayPal Point of Sale variant %s because '
                        . 'more than one WooCommerce product is linked to it',
                        __CLASS__,
                        $variantUuid
                    )
                );

                continue;
            } catch (IdNotFoundException $exception) {
                $this->logger->warning(
                    sprintf(
                        '%s: could not find local variant ID for PayPal Point of Sale UUID %s',
                        __CLASS__,
                        $variantUuid
                    )
                );

                continue;
            }

            $remoteStockDiff = $balanceAfter - $balanceBefore;

            $this->logger->info(
                sprintf(
                    'Attempting to update stock of product %d with an amount of %d',
                    $localId,
                    $remoteStockDiff
                )
            );

            $this->inventoryBalanceChanged->execute(
                Context::fromArray(
                    [
                        // This salt prevents duplicate invocations of the same webhook message
                        'messageUuid' => (string) $payload->messageId(),
                        'localId' => $localId,
                        'change' => $remoteStockDiff,
                    ]
                ),
                new EphemeralJobRepository(),
                $this->logger
            );
        }
    }

    /**
     * @return array{0: array<string, int>, 1: array<string, int>} The balances before and after,
     *     each keyed by variant UUID.
     */
    private function storeBalancesBeforeAndAfter(array $eventPayload, string $storeLocationUuid): array
    {
        return [
            $this->storeBalancesByVariant($eventPayload['balanceBefore'] ?? [], $storeLocationUuid, 'balanceBefore'),
            $this->storeBalancesByVariant($eventPayload['balanceAfter'] ?? [], $storeLocationUuid, 'balanceAfter'),
        ];
    }

    /**
     * @return array<string, int> Balances keyed by variant UUID.
     */
    private function storeBalancesByVariant(
        mixed $entries,
        string $storeLocationUuid,
        string $listName
    ): array {

        if (!is_array($entries)) {
            $this->logger->warning(sprintf('%s is not a list of balances.', $listName));

            return [];
        }

        $balances = [];
        foreach ($entries as $entry) {
            if (
                !is_array($entry)
                || !is_string($entry['variantUuid'] ?? null)
                || !is_string($entry['locationUuid'] ?? '')
                || !is_numeric($entry['balance'] ?? null)
            ) {
                $this->logger->warning(sprintf('Skipping a malformed %s entry.', $listName));
                continue;
            }

            $variantUuid = $entry['variantUuid'];
            $locationUuid = $entry['locationUuid'] ?? null;
            $balance = (int) $entry['balance'];

            // Skip only entries that name another location, so a payload without locations still syncs.
            if ($locationUuid !== null && $locationUuid !== $storeLocationUuid) {
                $this->logger->info(
                    sprintf(
                        'Ignoring %s balance %d of variant %s in location %s, which is not the STORE location %s.',
                        $listName,
                        $balance,
                        $variantUuid,
                        $locationUuid,
                        $storeLocationUuid
                    )
                );
                continue;
            }

            $balances[$variantUuid] = $balance;
        }

        return $balances;
    }
}
