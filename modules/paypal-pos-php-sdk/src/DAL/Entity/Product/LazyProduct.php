<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\DAL\Entity\Product;

use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\API\Products\Products;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\DAL\Entity\Variant\LazyVariant;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\DAL\Entity\Variant\VariantInterface;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\Exception\IdNotFoundException;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\Exception\ZettleRestException;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\Map\MapRecordCreator;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\Map\OneToOneMapInterface;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\Uuid\Uuid;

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

        $postIdUuid = (string) Uuid::fromPostId($this->localId);
        if ($this->map->isLinkedToAnotherLocalId($this->base->uuid(), $this->localId)) {
            $this->base->setUuid($postIdUuid);
        }

        $remoteProduct = $this->findRemoteProduct($postIdUuid);
        if ($remoteProduct === null) {
            $this->syncedUuid = $this->productClient->create($this->base)->uuid();
            $this->map->createRecord($this->localId, $this->syncedUuid);

            return $this->syncedUuid;
        }

        $uuid = $remoteProduct->uuid();
        $this->syncedUuid = $uuid;
        $this->base->setUuid($uuid);
        $this->linkVariants($remoteProduct);
        $this->map->createRecord($this->localId, $uuid);

        return $uuid;
    }

    /**
     * Finds the PayPal POS product to reuse after the ID map was lost. Prefers the one under the post ID UUID,
     * because another product can hold the same base UUID, but reads that product only when the base UUID's
     * product exists, which saves a read for each new product. Known gap: once the base UUID's product is gone,
     * a product left under the post ID UUID is not found and is created again.
     */
    private function findRemoteProduct(string $postIdUuid): ?ProductInterface
    {
        $remoteProduct = $this->findRemoteProductByUuid($this->base->uuid());
        if ($remoteProduct === null || $this->base->uuid() === $postIdUuid) {
            return $remoteProduct;
        }

        return $this->findRemoteProductByUuid($postIdUuid) ?? $remoteProduct;
    }

    private function findRemoteProductByUuid(string $uuid): ?ProductInterface
    {
        try {
            return $this->productClient->read($uuid);
        } catch (ZettleRestException $exception) {
            return null;
        }
    }

    /**
     * Links the variants to the ones the reused product really has, because stock changes
     * from PayPal POS name the variant by its UUID.
     */
    private function linkVariants(ProductInterface $remoteProduct): void
    {
        $remoteVariantUuids = array_map(
            static fn (VariantInterface $variant): string => $variant->uuid(),
            $remoteProduct->variants()->all()
        );

        foreach ($this->base->variants()->all() as $variant) {
            if ($variant instanceof LazyVariant) {
                $variant->linkToRemoteVariant($remoteVariantUuids);
            }
        }
    }

    public function localId(): int
    {
        return $this->localId;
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
