<?php
declare(strict_types=1);

use MonkeryTestCase\BrainMonkeyWpTestCase;
use Syde\PayPal\PointOfSale\PhpSdk\API\Products\Products;
use Syde\PayPal\PointOfSale\PhpSdk\DAL\Entity\Product\LazyProduct;
use Syde\PayPal\PointOfSale\PhpSdk\DAL\Entity\Product\ProductInterface;
use Syde\PayPal\PointOfSale\PhpSdk\DAL\Entity\Product\ProductTransferInterface;
use Syde\PayPal\PointOfSale\PhpSdk\DAL\Entity\Variant\LazyVariant;
use Syde\PayPal\PointOfSale\PhpSdk\DAL\Entity\Variant\StockQuantityAwareInterface;
use Syde\PayPal\PointOfSale\PhpSdk\DAL\Entity\Variant\VariantCollection;
use Syde\PayPal\PointOfSale\PhpSdk\DAL\Entity\Variant\VariantInterface;
use Syde\PayPal\PointOfSale\PhpSdk\DAL\Entity\Variant\VariantTransferInterface;
use Syde\PayPal\PointOfSale\PhpSdk\Exception\AmbiguousIdException;
use Syde\PayPal\PointOfSale\PhpSdk\Exception\IdNotFoundException;
use Syde\PayPal\PointOfSale\PhpSdk\Exception\ZettleRestException;
use Syde\PayPal\PointOfSale\PhpSdk\Map\InMemoryMap;
use Syde\PayPal\PointOfSale\PhpSdk\Map\MapRecordCreator;
use Syde\PayPal\PointOfSale\PhpSdk\Map\OneToOneMapInterface;
use Syde\PayPal\PointOfSale\PhpSdk\Uuid\Uuid;

use function Brain\Monkey\Functions\when;

class LazyProductTest extends BrainMonkeyWpTestCase
{
    private const LOCAL_ID = 5;
    private const LEGACY_UUID = 'legacy-uuid';

    private $map;
    private $client;
    private $base;
    private string $baseUuid = self::LEGACY_UUID;
    private VariantCollection $baseVariants;

    protected function setUp(): void
    {
        parent::setUp();
        when('home_url')->justReturn('https://foo.bar');
        when('esc_html')->returnArg();

        $this->baseUuid = self::LEGACY_UUID;
        $this->baseVariants = new VariantCollection();
        $this->map = Mockery::mock(OneToOneMapInterface::class, MapRecordCreator::class);
        $this->map->allows('remoteId')->with(self::LOCAL_ID)->andThrow(new IdNotFoundException());
        $this->client = Mockery::mock(Products::class);

        $this->base = Mockery::mock(ProductTransferInterface::class);
        $this->base->allows('uuid')->andReturnUsing(fn (): string => $this->baseUuid);
        $this->base->allows('setUuid')->andReturnUsing(function (string $uuid): void {
            $this->baseUuid = $uuid;
        });
        $this->base->allows('variants')->andReturnUsing(fn (): VariantCollection => $this->baseVariants);
    }

    private function createTestee(): LazyProduct
    {
        return new LazyProduct(self::LOCAL_ID, $this->base, $this->client, $this->map);
    }

    private function fallbackUuid(): string
    {
        return (string) Uuid::fromPostId(self::LOCAL_ID);
    }

    private function remoteProduct(string $uuid, VariantInterface ...$variants)
    {
        $product = Mockery::mock(ProductInterface::class);
        $product->allows('uuid')->andReturn($uuid);
        $product->allows('variants')->andReturn(new VariantCollection(...$variants));

        return $product;
    }

    private function remoteVariant(string $uuid)
    {
        $variant = Mockery::mock(VariantInterface::class);
        $variant->allows('uuid')->andReturn($uuid);

        return $variant;
    }

    private function allowLegacyLookup($linked): void
    {
        if ($linked instanceof Throwable) {
            $this->map->allows('localId')->with(self::LEGACY_UUID)->andThrow($linked);

            return;
        }

        $this->map->allows('localId')->with(self::LEGACY_UUID)->andReturn($linked);
    }

    /**
     * GIVEN the ID map already has a record for the product
     * WHEN the UUID is requested
     * THEN the mapped UUID is returned without calling the API or writing a record
     */
    public function testUuidReturnsMappedUuidWithoutSyncing()
    {
        $map = Mockery::mock(OneToOneMapInterface::class, MapRecordCreator::class);
        $map->allows('remoteId')->with(self::LOCAL_ID)->andReturn('mapped-uuid');
        $map->shouldNotReceive('createRecord');
        $this->client->shouldNotReceive('read');
        $this->client->shouldNotReceive('create');

        $testee = new LazyProduct(self::LOCAL_ID, $this->base, $this->client, $map);

        $this->assertSame('mapped-uuid', $testee->uuid());
    }

    public function freeLegacyUuidProvider(): array
    {
        return [
            'legacy uuid is not linked anywhere' => [new IdNotFoundException()],
            'legacy uuid is already linked to this product' => [self::LOCAL_ID],
        ];
    }

    /**
     * GIVEN the legacy UUID is free and no product exists in PayPal POS under it
     * WHEN the UUID is requested
     * THEN the product is created without an additional lookup of the fallback UUID
     * AND the UUID of the created product is recorded
     *
     * @dataProvider freeLegacyUuidProvider
     */
    public function testUuidCreatesRemoteProductWithoutReadingFallbackWhenLegacyProductIsMissing($linked)
    {
        $this->allowLegacyLookup($linked);
        $created = $this->remoteProduct('created-uuid');
        $this->client->expects('read')->once()->with(self::LEGACY_UUID)->andThrow(new ZettleRestException());
        $this->client->expects('create')->with($this->base)->andReturn($created);
        $this->map->expects('createRecord')->with(self::LOCAL_ID, 'created-uuid')->andReturn(true);

        $this->assertSame('created-uuid', $this->createTestee()->uuid());
    }

    /**
     * GIVEN the legacy UUID is free and a product exists under it, but none under the fallback UUID
     * WHEN the UUID is requested
     * THEN the legacy product is adopted and recorded
     */
    public function testUuidAdoptsLegacyProductWhenFallbackProductIsMissing()
    {
        $this->allowLegacyLookup(new IdNotFoundException());
        $this->client->expects('read')->with(self::LEGACY_UUID)->andReturn($this->remoteProduct(self::LEGACY_UUID));
        $this->client->expects('read')->with($this->fallbackUuid())->andThrow(new ZettleRestException());
        $this->client->shouldNotReceive('create');
        $this->map->expects('createRecord')->with(self::LOCAL_ID, self::LEGACY_UUID)->andReturn(true);

        $this->assertSame(self::LEGACY_UUID, $this->createTestee()->uuid());
    }

    /**
     * GIVEN the legacy UUID is free, and products exist under both the legacy and the fallback UUID
     * WHEN the UUID is requested
     * THEN the product's own fallback product is adopted, not the legacy one
     * AND the fallback UUID is recorded and set on the base product
     */
    public function testUuidPrefersOwnFallbackProductOverLegacyProduct()
    {
        $fallback = $this->fallbackUuid();
        $this->allowLegacyLookup(new IdNotFoundException());
        $this->client->expects('read')->with(self::LEGACY_UUID)->andReturn($this->remoteProduct(self::LEGACY_UUID));
        $this->client->expects('read')->with($fallback)->andReturn($this->remoteProduct($fallback));
        $this->client->shouldNotReceive('create');
        $this->map->expects('createRecord')->with(self::LOCAL_ID, $fallback)->andReturn(true);

        $this->assertSame($fallback, $this->createTestee()->uuid());
        $this->assertSame($fallback, $this->baseUuid);
    }

    public function takenLegacyUuidProvider(): array
    {
        return [
            'legacy uuid is linked to another product' => [99],
            'legacy uuid is linked to several products' => [new AmbiguousIdException()],
        ];
    }

    /**
     * GIVEN the legacy UUID is already linked to another product and the fallback product exists
     * WHEN the UUID is requested
     * THEN only the fallback UUID is read, never the legacy one
     * AND the fallback product is adopted and recorded
     *
     * @dataProvider takenLegacyUuidProvider
     */
    public function testUuidAdoptsFallbackProductWhenLegacyUuidIsTaken($linked)
    {
        $fallback = $this->fallbackUuid();
        $this->allowLegacyLookup($linked);
        $this->client->expects('read')->once()->with($fallback)->andReturn($this->remoteProduct($fallback));
        $this->client->shouldNotReceive('create');
        $this->map->expects('createRecord')->with(self::LOCAL_ID, $fallback)->andReturn(true);

        $this->assertSame($fallback, $this->createTestee()->uuid());
    }

    /**
     * GIVEN the legacy UUID is taken and the fallback product does not exist in PayPal POS
     * WHEN the UUID is requested
     * THEN the product is created with the fallback UUID
     *
     * @dataProvider takenLegacyUuidProvider
     */
    public function testUuidCreatesProductWithFallbackUuidWhenLegacyUuidIsTaken($linked)
    {
        $fallback = $this->fallbackUuid();
        $this->allowLegacyLookup($linked);
        $this->client->expects('read')->once()->with($fallback)->andThrow(new ZettleRestException());
        $this->client->expects('create')->once()->andReturnUsing(
            function (ProductTransferInterface $product) use ($fallback): ProductInterface {
                $this->assertSame($fallback, $product->uuid());

                return $this->remoteProduct($fallback);
            }
        );
        $this->map->expects('createRecord')->with(self::LOCAL_ID, $fallback)->andReturn(true);

        $this->assertSame($fallback, $this->createTestee()->uuid());
    }

    /**
     * GIVEN an existing remote product is adopted
     * WHEN the UUID is requested
     * THEN a lazy variant is linked to the matching remote variant UUID
     * AND variants that are not lazy are left alone
     */
    public function testUuidLinksLazyVariantsToAdoptedProductVariants()
    {
        $this->allowLegacyLookup(new IdNotFoundException());
        $variantMap = new InMemoryMap();
        $this->baseVariants->add($this->createLazyVariant(55, 'legacy-variant-uuid', $variantMap));
        $this->baseVariants->add(Mockery::mock(VariantInterface::class));
        $remote = $this->remoteProduct(
            self::LEGACY_UUID,
            $this->remoteVariant('legacy-variant-uuid'),
            $this->remoteVariant('remote-2')
        );
        $this->client->allows('read')->with(self::LEGACY_UUID)->andReturn($remote);
        $this->client->allows('read')->with($this->fallbackUuid())->andThrow(new ZettleRestException());
        $this->map->allows('createRecord')->andReturn(true);

        $this->createTestee()->uuid();

        $this->assertSame('legacy-variant-uuid', $variantMap->remoteId(55));
    }

    private function createLazyVariant(int $localId, string $uuid, InMemoryMap $map): LazyVariant
    {
        $base = Mockery::mock(VariantTransferInterface::class, StockQuantityAwareInterface::class);
        $base->allows('uuid')->andReturnUsing(function () use (&$uuid): string {
            return $uuid;
        });
        $base->allows('setUuid')->andReturnUsing(function (string $newUuid) use (&$uuid): void {
            $uuid = $newUuid;
        });

        return new LazyVariant($localId, $base, $map);
    }

    /**
     * GIVEN no remote product exists and a new one is created
     * WHEN the UUID is requested
     * THEN no variant is linked
     */
    public function testUuidDoesNotLinkVariantsWhenProductIsCreated()
    {
        $this->allowLegacyLookup(new IdNotFoundException());
        $variantMap = new InMemoryMap();
        $this->baseVariants->add($this->createLazyVariant(55, 'legacy-variant-uuid', $variantMap));
        $this->client->allows('read')->andThrow(new ZettleRestException());
        $this->client->allows('create')->andReturn($this->remoteProduct('created-uuid'));
        $this->map->allows('createRecord')->andReturn(true);

        $this->assertSame('created-uuid', $this->createTestee()->uuid());

        $this->expectException(IdNotFoundException::class);
        $variantMap->remoteId(55);
    }

    /**
     * GIVEN the ID map was dropped, product A owns the legacy UUID in PayPal POS,
     *       and product B's own fallback product exists with B's fallback variant
     * WHEN product B relinks and its UUID is requested
     * THEN B's variant is linked to its own fallback variant UUID, not to A's legacy variant UUID
     */
    public function testRelinkingProductLinksVariantToItsOwnFallbackVariant()
    {
        $variantLocalId = 55;
        $legacyVariantUuid = 'legacy-variant-uuid';
        $fallbackVariantUuid = (string) Uuid::fromPostId($variantLocalId);
        $fallbackProductUuid = $this->fallbackUuid();

        $variantMap = new InMemoryMap();
        $variantBaseUuid = $legacyVariantUuid;
        $variantBase = Mockery::mock(VariantTransferInterface::class, StockQuantityAwareInterface::class);
        $variantBase->allows('uuid')->andReturnUsing(function () use (&$variantBaseUuid): string {
            return $variantBaseUuid;
        });
        $variantBase->allows('setUuid')->andReturnUsing(function (string $uuid) use (&$variantBaseUuid): void {
            $variantBaseUuid = $uuid;
        });
        $this->baseVariants->add(new LazyVariant($variantLocalId, $variantBase, $variantMap));

        $productMap = new InMemoryMap();
        $this->client->allows('read')->with(self::LEGACY_UUID)->andReturn(
            $this->remoteProduct(self::LEGACY_UUID, $this->remoteVariant($legacyVariantUuid))
        );
        $this->client->allows('read')->with($fallbackProductUuid)->andReturn(
            $this->remoteProduct($fallbackProductUuid, $this->remoteVariant($fallbackVariantUuid))
        );

        $testee = new LazyProduct(self::LOCAL_ID, $this->base, $this->client, $productMap);
        $testee->uuid();

        $this->assertSame($fallbackProductUuid, $productMap->remoteId(self::LOCAL_ID));
        $this->assertSame($fallbackVariantUuid, $variantMap->remoteId($variantLocalId));
    }
}
