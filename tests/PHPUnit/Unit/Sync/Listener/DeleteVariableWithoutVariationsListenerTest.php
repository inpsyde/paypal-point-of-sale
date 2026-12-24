<?php

declare(strict_types=1);

namespace Syde\PayPal\PointOfSale\Tests\Unit\Sync\Listener;

use Mockery;
use Mockery\MockInterface;
use Psr\Log\LoggerInterface;
use Syde\PayPal\PointOfSale\PhpSdk\API\Products\Products;
use Syde\PayPal\PointOfSale\PhpSdk\DAL\Entity\Product\ProductInterface;
use Syde\PayPal\PointOfSale\PhpSdk\DAL\Entity\Variant\VariantCollection;
use Syde\PayPal\PointOfSale\PhpSdk\DAL\Entity\Variant\VariantTransferInterface;
use Syde\PayPal\PointOfSale\PhpSdk\Exception\AmbiguousIdException;
use Syde\PayPal\PointOfSale\PhpSdk\Exception\IdNotFoundException;
use Syde\PayPal\PointOfSale\PhpSdk\Map\MapRecordCreator;
use Syde\PayPal\PointOfSale\PhpSdk\Map\OneToOneMapInterface;
use Syde\PayPal\PointOfSale\Sync\Listener\DeleteVariableWithoutVariationsListener;
use Syde\PayPal\PointOfSale\Test\MonkeryTestCase;
use WC_Product_Variable;

class DeleteVariableWithoutVariationsListenerTest extends MonkeryTestCase
{
    private const PRODUCT_ID = 5;
    private const UUID = 'product-uuid';
    private const VARIANT_UUID = 'variant-uuid';

    private MockInterface $productMap;

    private MockInterface $variantMap;

    private MockInterface&Products $productsClient;

    private DeleteVariableWithoutVariationsListener $sut;

    private WC_Product_Variable $product;

    /** @var list<VariantTransferInterface> */
    private array $remoteVariants = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->productMap = Mockery::mock(OneToOneMapInterface::class . ', ' . MapRecordCreator::class);
        $this->variantMap = Mockery::mock(OneToOneMapInterface::class . ', ' . MapRecordCreator::class);
        $this->productsClient = Mockery::mock(Products::class);

        $remoteProduct = Mockery::mock(ProductInterface::class);
        $remoteProduct->allows('variants')->andReturnUsing(
            fn(): VariantCollection => new VariantCollection(...$this->remoteVariants)
        );
        $this->productsClient->allows('read')->with(self::UUID)->andReturn($remoteProduct);

        $this->productMap->allows('remoteId')->with(self::PRODUCT_ID)->andReturn(self::UUID);

        $this->product = Mockery::mock(WC_Product_Variable::class);
        $this->product->allows('get_available_variations')->andReturn([]);
        $this->product->allows('get_id')->andReturn(self::PRODUCT_ID);

        $this->sut = new DeleteVariableWithoutVariationsListener(
            $this->productMap,
            $this->variantMap,
            $this->productsClient,
            Mockery::mock(LoggerInterface::class)->shouldIgnoreMissing()
        );
    }

    /**
     * GIVEN a variable product without variations whose PayPal POS product is shared with another WooCommerce product
     * WHEN the product is saved
     * THEN the PayPal POS product is not deleted
     * AND only this product's link is removed, leaving the variant links untouched
     */
    public function testSharedUuidIsNotDeletedAndOnlyProductLinkIsRemoved(): void
    {
        $this->productMap->allows('isLinkedToAnotherLocalId')->with(self::UUID, self::PRODUCT_ID)->andReturn(true);
        $this->productsClient->shouldNotReceive('delete');
        $this->productMap->expects('deleteRecord')->with(self::PRODUCT_ID, self::UUID)->once()->andReturn(true);
        $this->variantMap->shouldNotReceive('deleteRecord');

        ($this->sut)($this->product, $this->product);
    }

    /**
     * GIVEN a variable product without variations whose PayPal POS product is linked to it alone
     * WHEN the product is saved
     * THEN the PayPal POS product is deleted
     * AND the product's link is removed
     */
    public function testUniqueUuidIsDeleted(): void
    {
        $this->productMap->allows('isLinkedToAnotherLocalId')->with(self::UUID, self::PRODUCT_ID)->andReturn(false);
        $this->productsClient->expects('delete')->with(self::UUID)->once()->andReturn(true);
        $this->productMap->expects('deleteRecord')->with(self::PRODUCT_ID, self::UUID)->once()->andReturn(true);

        ($this->sut)($this->product, $this->product);
    }

    /**
     * GIVEN a remote product with a variant UUID that is linked to exactly one variation
     * WHEN the variable product without variations is saved
     * THEN the link of that variation is removed
     */
    public function testUniqueVariantUuidLinkIsRemoved(): void
    {
        $this->givenRemoteVariant(self::VARIANT_UUID);
        $this->productMap->allows('isLinkedToAnotherLocalId')->with(self::UUID, self::PRODUCT_ID)->andReturn(false);
        $this->productsClient->allows('delete')->with(self::UUID)->andReturn(true);
        $this->productMap->allows('deleteRecord')->andReturn(true);
        $this->variantMap->allows('localId')->with(self::VARIANT_UUID)->andReturn(30);
        $this->variantMap->expects('deleteRecord')->with(30, self::VARIANT_UUID)->once()->andReturn(true);

        ($this->sut)($this->product, $this->product);
    }

    /**
     * GIVEN a remote variant UUID that is linked to several variations, and one child of this product is linked to it
     * WHEN the variable product without variations is saved
     * THEN the product is deleted remotely and its link removed
     * AND only the link of the matching child variation is removed
     */
    public function testAmbiguousVariantUuidIsUnlinkedFromTheMatchingChildOnly(): void
    {
        $this->givenRemoteVariant(self::VARIANT_UUID);
        $this->productMap->allows('isLinkedToAnotherLocalId')->with(self::UUID, self::PRODUCT_ID)->andReturn(false);
        $this->productsClient->expects('delete')->with(self::UUID)->once()->andReturn(true);
        $this->productMap->expects('deleteRecord')->with(self::PRODUCT_ID, self::UUID)->once()->andReturn(true);
        $this->variantMap->allows('localId')->with(self::VARIANT_UUID)->andThrow(new AmbiguousIdException('shared'));
        $this->product->allows('get_children')->andReturn([11, 12]);
        $this->variantMap->allows('remoteId')->with(11)->andThrow(new IdNotFoundException('none'));
        $this->variantMap->allows('remoteId')->with(12)->andReturn(self::VARIANT_UUID);
        $this->variantMap->expects('deleteRecord')->with(12, self::VARIANT_UUID)->once()->andReturn(true);

        ($this->sut)($this->product, $this->product);
    }

    /**
     * GIVEN a remote variant UUID that is linked to several variations, and no child of this product is linked to it
     * WHEN the variable product without variations is saved
     * THEN no variation link is removed
     */
    public function testAmbiguousVariantUuidWithoutMatchingChildRemovesNoLink(): void
    {
        $this->givenRemoteVariant(self::VARIANT_UUID);
        $this->productMap->allows('isLinkedToAnotherLocalId')->with(self::UUID, self::PRODUCT_ID)->andReturn(false);
        $this->productsClient->allows('delete')->with(self::UUID)->andReturn(true);
        $this->productMap->allows('deleteRecord')->andReturn(true);
        $this->variantMap->allows('localId')->with(self::VARIANT_UUID)->andThrow(new AmbiguousIdException('shared'));
        $this->product->allows('get_children')->andReturn([11, 12]);
        $this->variantMap->allows('remoteId')->with(11)->andThrow(new IdNotFoundException('none'));
        $this->variantMap->allows('remoteId')->with(12)->andReturn('other-variant-uuid');
        $this->variantMap->shouldNotReceive('deleteRecord');

        ($this->sut)($this->product, $this->product);
    }

    private function givenRemoteVariant(string $uuid): void
    {
        $variant = Mockery::mock(VariantTransferInterface::class);
        $variant->allows('uuid')->andReturn($uuid);
        $this->remoteVariants = [$variant];
    }
}
