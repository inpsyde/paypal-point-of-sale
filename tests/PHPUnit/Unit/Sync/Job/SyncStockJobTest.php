<?php

declare(strict_types=1);

namespace Syde\PayPal\PointOfSale\Tests\Unit\Sync\Job;

use Brain\Monkey\Functions;
use Inpsyde\Queue\Queue\Job\Context;
use Inpsyde\Queue\Queue\Job\EphemeralJobRepository;
use Inpsyde\Queue\Queue\Job\Job;
use Mockery;
use Mockery\MockInterface;
use Psr\Log\LoggerInterface;
use Syde\PayPal\PointOfSale\PhpSdk\API\Inventory\Inventory;
use Syde\PayPal\PointOfSale\PhpSdk\Builder\BuilderInterface;
use Syde\PayPal\PointOfSale\PhpSdk\DAL\Entity\Inventory\Inventory as InventoryEntity;
use Syde\PayPal\PointOfSale\PhpSdk\DAL\Entity\Product\ProductInterface;
use Syde\PayPal\PointOfSale\PhpSdk\DAL\Entity\Variant\VariantCollection;
use Syde\PayPal\PointOfSale\PhpSdk\DAL\Entity\Variant\VariantInterface;
use Syde\PayPal\PointOfSale\PhpSdk\DAL\Entity\VariantInventoryState\VariantInventoryStateCollection;
use Syde\PayPal\PointOfSale\PhpSdk\Map\InMemoryMap;
use Syde\PayPal\PointOfSale\Sync\Job\SyncStockJob;
use Syde\PayPal\PointOfSale\Test\MonkeryTestCase;
use WC_Product;

class SyncStockJobTest extends MonkeryTestCase
{
    private const PRODUCT_ID = 7;
    private const PRODUCT_UUID = 'product-uuid';
    private const VARIANT_UUID = 'variant-uuid';

    private MockInterface&Inventory $inventoryClient;

    private LoggerInterface $logger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->inventoryClient = Mockery::mock(Inventory::class);
        $this->logger = Mockery::mock(LoggerInterface::class)->shouldIgnoreMissing();

        $wcProduct = Mockery::mock(WC_Product::class);
        $wcProduct->allows('is_type')->andReturn(false);
        $wcProduct->allows('get_id')->andReturn(self::PRODUCT_ID);
        $wcProduct->allows('get_stock_quantity')->andReturn(5);

        Functions\when('wc_get_product')->justReturn($wcProduct);
        Functions\when('wp_cache_flush_runtime')->justReturn(true);

        $this->inventoryClient->allows('productInventory')->andReturn(
            new InventoryEntity(new VariantInventoryStateCollection([]))
        );
    }

    /**
     * GIVEN a simple product whose variant UUID is also linked to another WooCommerce product
     * WHEN its stock is synced
     * THEN no stock is moved at PayPal POS
     */
    public function testStockOfVariantLinkedToSeveralProductsIsNotMoved(): void
    {
        $map = new InMemoryMap([self::PRODUCT_ID => [self::VARIANT_UUID], 8 => [self::VARIANT_UUID]]);
        $this->inventoryClient->shouldNotReceive('moveStock');

        $result = $this->sut($map)->execute($this->context(), new EphemeralJobRepository(), $this->logger);

        self::assertTrue($result);
    }

    /**
     * GIVEN a simple product whose variant UUID is linked to this product only
     * WHEN its stock is synced
     * THEN the missing stock is moved to PayPal POS
     */
    public function testStockOfUniquelyLinkedVariantIsMoved(): void
    {
        $map = new InMemoryMap([self::PRODUCT_ID => [self::VARIANT_UUID]]);
        $this->inventoryClient->expects('moveStock')
            ->with(self::PRODUCT_UUID, self::VARIANT_UUID, 'SUPPLIER', 'STORE', 5)
            ->once();

        $result = $this->sut($map)->execute($this->context(), new EphemeralJobRepository(), $this->logger);

        self::assertTrue($result);
    }

    private function sut(InMemoryMap $map): SyncStockJob
    {
        $product = Mockery::mock(ProductInterface::class);
        $product->allows('uuid')->andReturn(self::PRODUCT_UUID);

        $variant = Mockery::mock(VariantInterface::class);
        $variant->allows('uuid')->andReturn(self::VARIANT_UUID);

        $builder = Mockery::mock(BuilderInterface::class);
        $builder->allows('build')->with(ProductInterface::class, Mockery::any())->andReturn($product);
        $builder->allows('build')->with(VariantCollection::class, Mockery::any())
            ->andReturn(new VariantCollection($variant));

        return new SyncStockJob(
            $this->inventoryClient,
            $builder,
            $map,
            100000,
            Mockery::mock(Job::class)
        );
    }

    private function context(): Context
    {
        return Context::fromArray(['productId' => self::PRODUCT_ID, 'frontOffice' => false], 1);
    }
}
