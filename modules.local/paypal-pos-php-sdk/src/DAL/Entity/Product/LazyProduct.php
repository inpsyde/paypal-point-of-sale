<?php

declare(strict_types=1);

namespace Syde\PayPal\PointOfSale\PhpSdk\DAL\Entity\Product;

use Syde\PayPal\PointOfSale\PhpSdk\API\Products\Products;
use Syde\PayPal\PointOfSale\PhpSdk\Exception\AmbiguousIdException;
use Syde\PayPal\PointOfSale\PhpSdk\Exception\IdNotFoundException;
use Syde\PayPal\PointOfSale\PhpSdk\Exception\ZettleRestException;
use Syde\PayPal\PointOfSale\PhpSdk\Map\MapRecordCreator;
use Syde\PayPal\PointOfSale\PhpSdk\Map\OneToOneMapInterface;
use Syde\PayPal\PointOfSale\PhpSdk\Uuid\Uuid;

/**
 * A Decorator for regular product instances. LazyProducts will automatically sync themselves
 * to Zettle as soon as their uuid() getter is called.
 */
class LazyProduct implements ProductTransferInterface
{
    use ProductGetterDecoratorTrait;
    use ProductSetterDecoratorTrait;

    private ProductTransferInterface $base;

    private ?string $syncedUuid = null;

    private Products $productClient;

    private OneToOneMapInterface&MapRecordCreator $map;

    private int $localId;

    public function __construct(
        int $localId,
        ProductTransferInterface $base,
        Products $productClient,
        OneToOneMapInterface&MapRecordCreator $map
    ) {

        $this->localId = $localId;
        $this->base = $base;
        $this->productClient = $productClient;
        $this->map = $map;
    }

    /**
     * @throws ZettleRestException
     */
    public function uuid(): string
    {
        if ($this->syncedUuid) {
            return $this->syncedUuid;
        }
        try {
            /**
             * Check if an ID-map entry has been added since the creation of this instance.
             * This might happen because of a concurrent web request.
             */
            $this->syncedUuid = $this->map->remoteId($this->localId());

            return $this->syncedUuid;
        } catch (IdNotFoundException $exception) {
        }

        if ($this->isLinkedToAnotherLocalId($this->base->uuid())) {
            $this->base->setUuid((string) Uuid::fromPostId($this->localId));
        }

        $baseUuid = $this->base->uuid();
        // Reuse the PayPal POS product with this UUID if it exists, so a lost ID map does not create a duplicate.
        try {
            $this->productClient->read($baseUuid);
            $this->syncedUuid = $this->base->uuid();
        } catch (ZettleRestException $exception) {
            /**
             * Alright, try to create the product on Zettle
             */
            $result = $this->productClient->create($this->base);
            $this->syncedUuid = $result->uuid();
        }
        $this->map->createRecord($this->localId, $this->syncedUuid);

        return $this->syncedUuid;
    }

    public function localId(): int
    {
        return $this->localId;
    }

    private function isLinkedToAnotherLocalId(string $uuid): bool
    {
        try {
            return $this->map->localId($uuid) !== $this->localId;
        } catch (AmbiguousIdException $exception) {
            return true;
        } catch (IdNotFoundException $exception) {
            return false;
        }
    }

    protected function baseProduct(): ProductInterface
    {
        return $this->base;
    }

    protected function baseWritableProduct(): WritableProductInterface
    {
        return $this->base;
    }
}
