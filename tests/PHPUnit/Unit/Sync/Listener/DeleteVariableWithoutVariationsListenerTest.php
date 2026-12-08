<?php

declare(strict_types=1);

namespace Syde\PayPal\PointOfSale\Tests\Unit\Sync\Listener;

use Mockery;
use Mockery\MockInterface;
use Psr\Log\LoggerInterface;
use Syde\PayPal\PointOfSale\PhpSdk\API\Products\Products;
use Syde\PayPal\PointOfSale\PhpSdk\DAL\Entity\Product\ProductInterface;
use Syde\PayPal\PointOfSale\PhpSdk\DAL\Entity\Variant\VariantCollection;
use Syde\PayPal\PointOfSale\PhpSdk\Exception\AmbiguousIdException;
use Syde\PayPal\PointOfSale\PhpSdk\Map\MapRecordCreator;
use Syde\PayPal\PointOfSale\PhpSdk\Map\OneToOneMapInterface;
use Syde\PayPal\PointOfSale\Sync\Listener\DeleteVariableWithoutVariationsListener;
use Syde\PayPal\PointOfSale\Test\MonkeryTestCase;
use WC_Product_Variable;

class DeleteVariableWithoutVariationsListenerTest extends MonkeryTestCase
{
    private const PRODUCT_ID = 5;
    private const UUID = 'product-uuid';

    private MockInterface $productMap;

    private MockInterface $variantMap;

    private MockInterface&Products $productsClient;

    private DeleteVariableWithoutVariationsListener $sut;

    private WC_Product_Variable $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->productMap = Mockery::mock(OneToOneMapInterface::class . ', ' . MapRecordCreator::class);
        $this->variantMap = Mockery::mock(OneToOneMapInterface::class . ', ' . MapRecordCreator::class);
        $this->productsClient = Mockery::mock(Products::class);

        $remoteProduct = Mockery::mock(ProductInterface::class);
        $remoteProduct->allows('variants')->andReturn(new VariantCollection());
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
        $this->productMap->allows('localId')->with(self::UUID)->andThrow(new AmbiguousIdException('shared'));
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
        $this->productMap->allows('localId')->with(self::UUID)->andReturn(self::PRODUCT_ID);
        $this->productsClient->expects('delete')->with(self::UUID)->once()->andReturn(true);
        $this->productMap->expects('deleteRecord')->with(self::PRODUCT_ID, self::UUID)->once()->andReturn(true);

        ($this->sut)($this->product, $this->product);
    }
}
