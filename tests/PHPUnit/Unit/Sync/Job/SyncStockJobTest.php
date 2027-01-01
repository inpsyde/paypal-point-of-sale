<?php

declare(strict_types=1);

namespace Syde\PayPal\PointOfSale\Tests\Unit\Sync\Job;

use Brain\Monkey\Functions;
use Inpsyde\Queue\Queue\Job\Context;
use Inpsyde\Queue\Queue\Job\EphemeralJobRepository;
use Inpsyde\Queue\Queue\Job\Job;
use Inpsyde\WcProductContracts\ProductType;
use Inpsyde\Wp\HttpClient\Exception\NetworkException;
use Mockery;
use Mockery\MockInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Log\LoggerInterface;
use Syde\PayPal\PointOfSale\PhpSdk\API\Inventory\Inventory;
use Syde\PayPal\PointOfSale\PhpSdk\Builder\BuilderInterface;
use Syde\PayPal\PointOfSale\PhpSdk\DAL\Entity\Inventory\Inventory as InventoryEntity;
use Syde\PayPal\PointOfSale\PhpSdk\DAL\Entity\Product\ProductInterface;
use Syde\PayPal\PointOfSale\PhpSdk\DAL\Entity\Variant\VariantCollection;
use Syde\PayPal\PointOfSale\PhpSdk\DAL\Entity\Variant\VariantInterface;
use Syde\PayPal\PointOfSale\PhpSdk\DAL\Entity\VariantInventoryState\VariantInventoryState;
use Syde\PayPal\PointOfSale\PhpSdk\DAL\Entity\VariantInventoryState\VariantInventoryStateCollection;
use Syde\PayPal\PointOfSale\PhpSdk\Exception\ZettleRestException;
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
        $wcProduct->allows('is_type')->andReturn(false)->byDefault();
        $wcProduct->allows('get_id')->andReturn(self::PRODUCT_ID);
        $wcProduct->allows('get_stock_quantity')->andReturn(5);

        Functions\when('wc_get_product')->justReturn($wcProduct);
        Functions\when('wp_cache_flush_runtime')->justReturn(true);
        Functions\when('get_current_blog_id')->justReturn(1);

        $this->inventoryClient->allows('productInventory')->andReturn(
            new InventoryEntity(new VariantInventoryStateCollection([]))
        )->byDefault();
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

    /**
     * GIVEN unsynced stock
     * WHEN moving it fails
     * THEN only a recoverable failure is retried
     *
     * @dataProvider failedMovementProvider
     */
    public function testFailedMovement(ZettleRestException $failure, bool $isDone): void
    {
        $map = new InMemoryMap([self::PRODUCT_ID => [self::VARIANT_UUID]]);
        $this->inventoryClient->allows('moveStock')->andThrow($failure);

        $result = $this->sut($map)->execute($this->context(), new EphemeralJobRepository(), $this->logger);

        self::assertSame($isDone, $result);
    }

    public function failedMovementProvider(): array
    {
        $timeout = new NetworkException('', 0, null, Mockery::mock(RequestInterface::class));
        $notTracked = ['errorType' => ZettleRestException::TYPE_PRODUCT_NOT_TRACKED];

        return [
            'rate limit' => [new ZettleRestException('', 429), false],
            'timeout' => [new ZettleRestException('', 0, [], [], $timeout), false],
            'untracked product' => [new ZettleRestException('', 400, $notTracked), false],
            'bad request' => [new ZettleRestException('', 400), true],
        ];
    }

    /**
     * GIVEN a large stock change
     * WHEN its second movement fails temporarily
     * THEN the job is retried
     */
    public function testFailedRemainder(): void
    {
        $map = new InMemoryMap([self::PRODUCT_ID => [self::VARIANT_UUID]]);
        $this->inventoryClient->expects('moveStock')->twice()->andReturnUsing(
            static fn () => null,
            static fn () => throw new ZettleRestException('', 503)
        );

        $result = $this->sut($map, 2)->execute($this->context(), new EphemeralJobRepository(), $this->logger);

        self::assertFalse($result);
    }

    /**
     * GIVEN a large front office sale
     * WHEN it is synced
     * THEN all of it is moved to sold
     */
    public function testLargeSale(): void
    {
        $map = new InMemoryMap([self::PRODUCT_ID => [self::VARIANT_UUID]]);
        $remoteStock = 10;
        $movements = [];
        $this->inventoryClient->allows('productInventory')->andReturnUsing(
            static function () use (&$remoteStock): InventoryEntity {
                return new InventoryEntity(new VariantInventoryStateCollection([
                    new VariantInventoryState('store-uuid', self::PRODUCT_UUID, self::VARIANT_UUID, $remoteStock),
                ]));
            }
        );
        $this->inventoryClient->allows('moveStock')->andReturnUsing(
            static function (string $product, string $variant, string $from, string $to, int $change) use (
                &$remoteStock,
                &$movements
            ): void {
                $movements[] = [$from, $to, $change];
                $remoteStock -= $change;
            }
        );

        $result = $this->sut($map, 2)->execute($this->context(true), new EphemeralJobRepository(), $this->logger);

        self::assertTrue($result);
        self::assertSame([['STORE', 'SOLD', 2], ['STORE', 'SOLD', 2], ['STORE', 'SOLD', 1]], $movements);
    }

    /**
     * GIVEN a product with two unsynced variations
     * WHEN moving the first one fails temporarily
     * THEN the second still moves and the job is retried
     */
    public function testOtherVariationsSync(): void
    {
        wc_get_product(self::PRODUCT_ID)->allows('is_type')->with(ProductType::VARIABLE)->andReturn(true);
        $map = new InMemoryMap([11 => ['first'], 12 => ['second']]);
        $this->inventoryClient->expects('moveStock')
            ->with(self::PRODUCT_UUID, 'second', 'SUPPLIER', 'STORE', 5);
        $this->inventoryClient->allows('moveStock')->andThrow(new ZettleRestException('', 503));

        $result = $this->sut($map, variantUuids: ['first', 'second'])
            ->execute($this->context(), new EphemeralJobRepository(), $this->logger);

        self::assertFalse($result);
    }

    private function sut(
        InMemoryMap $map,
        int $maxStockChange = 100000,
        array $variantUuids = [self::VARIANT_UUID]
    ): SyncStockJob {

        $product = Mockery::mock(ProductInterface::class);
        $product->allows('uuid')->andReturn(self::PRODUCT_UUID);

        $variants = array_map(static function (string $uuid): VariantInterface {
            $variant = Mockery::mock(VariantInterface::class);
            $variant->allows('uuid')->andReturn($uuid);

            return $variant;
        }, $variantUuids);

        $builder = Mockery::mock(BuilderInterface::class);
        $builder->allows('build')->with(ProductInterface::class, Mockery::any())->andReturn($product);
        $builder->allows('build')->with(VariantCollection::class, Mockery::any())
            ->andReturn(new VariantCollection(...$variants));

        return new SyncStockJob(
            $this->inventoryClient,
            $builder,
            $map,
            $maxStockChange,
            Mockery::mock(Job::class)
        );
    }

    private function context(bool $isFrontOffice = false): Context
    {
        return Context::fromArray(['productId' => self::PRODUCT_ID, 'frontOffice' => $isFrontOffice], 1);
    }
}
