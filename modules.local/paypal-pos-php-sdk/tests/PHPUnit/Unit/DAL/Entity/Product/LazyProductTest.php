<?php
declare(strict_types=1);

use MonkeryTestCase\BrainMonkeyWpTestCase;
use Syde\PayPal\PointOfSale\PhpSdk\API\Products\Products;
use Syde\PayPal\PointOfSale\PhpSdk\DAL\Entity\Product\LazyProduct;
use Syde\PayPal\PointOfSale\PhpSdk\DAL\Entity\Product\ProductInterface;
use Syde\PayPal\PointOfSale\PhpSdk\DAL\Entity\Product\ProductTransferInterface;
use Syde\PayPal\PointOfSale\PhpSdk\Exception\AmbiguousIdException;
use Syde\PayPal\PointOfSale\PhpSdk\Exception\IdNotFoundException;
use Syde\PayPal\PointOfSale\PhpSdk\Exception\ZettleRestException;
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

    protected function setUp(): void
    {
        parent::setUp();
        when('home_url')->justReturn('https://foo.bar');

        $this->baseUuid = self::LEGACY_UUID;
        $this->map = Mockery::mock(OneToOneMapInterface::class, MapRecordCreator::class);
        $this->map->allows('remoteId')->with(self::LOCAL_ID)->andThrow(new IdNotFoundException());
        $this->client = Mockery::mock(Products::class);

        $this->base = Mockery::mock(ProductTransferInterface::class);
        $this->base->allows('uuid')->andReturnUsing(fn (): string => $this->baseUuid);
        $this->base->allows('setUuid')->andReturnUsing(function (string $uuid): void {
            $this->baseUuid = $uuid;
        });
    }

    private function createTestee(): LazyProduct
    {
        return new LazyProduct(self::LOCAL_ID, $this->base, $this->client, $this->map);
    }

    private function fallbackUuid(): string
    {
        return (string) Uuid::fromPostId(self::LOCAL_ID);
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

    public function keepsLegacyUuidProvider(): array
    {
        return [
            'legacy uuid is not linked anywhere' => [new IdNotFoundException()],
            'legacy uuid is already linked to this product' => [self::LOCAL_ID],
        ];
    }

    /**
     * GIVEN the legacy UUID is free or linked to this very product, and exists in PayPal POS
     * WHEN the UUID is requested
     * THEN the legacy UUID is adopted and recorded in the ID map
     *
     * @dataProvider keepsLegacyUuidProvider
     */
    public function testUuidKeepsLegacyUuidAndRelinksExistingRemoteProduct($linked)
    {
        $this->allowLegacyLookup($linked);
        $this->client->expects('read')->with(self::LEGACY_UUID)->andReturn(Mockery::mock(ProductInterface::class));
        $this->client->shouldNotReceive('create');
        $this->map->expects('createRecord')->with(self::LOCAL_ID, self::LEGACY_UUID)->andReturn(true);

        $this->assertSame(self::LEGACY_UUID, $this->createTestee()->uuid());
    }

    /**
     * GIVEN the legacy UUID is free and the product does not exist in PayPal POS
     * WHEN the UUID is requested
     * THEN the product is created and the UUID of the created product is recorded
     */
    public function testUuidCreatesRemoteProductWhenLegacyUuidDoesNotExist()
    {
        $this->allowLegacyLookup(new IdNotFoundException());
        $created = Mockery::mock(ProductInterface::class);
        $created->allows('uuid')->andReturn('created-uuid');
        $this->client->allows('read')->andThrow(new ZettleRestException());
        $this->client->expects('create')->with($this->base)->andReturn($created);
        $this->map->expects('createRecord')->with(self::LOCAL_ID, 'created-uuid')->andReturn(true);

        $this->assertSame('created-uuid', $this->createTestee()->uuid());
    }

    public function conflictingLegacyUuidProvider(): array
    {
        return [
            'legacy uuid is linked to another product' => [99],
            'legacy uuid is linked to several products' => [new AmbiguousIdException()],
        ];
    }

    /**
     * GIVEN the legacy UUID is already linked to another product
     * WHEN the UUID is requested
     * THEN the product switches to the post ID based UUID for lookup and creation
     * AND the post ID based UUID is recorded in the ID map
     *
     * @dataProvider conflictingLegacyUuidProvider
     */
    public function testUuidFallsBackToPostIdUuidWhenLegacyUuidIsTaken($linked)
    {
        $fallback = $this->fallbackUuid();
        $this->allowLegacyLookup($linked);
        $this->client->expects('read')->with($fallback)->andReturn(Mockery::mock(ProductInterface::class));
        $this->map->expects('createRecord')->with(self::LOCAL_ID, $fallback)->andReturn(true);

        $this->assertSame($fallback, $this->createTestee()->uuid());
    }

    /**
     * GIVEN the legacy UUID is taken and the fallback product does not exist in PayPal POS
     * WHEN the UUID is requested
     * THEN the product is created with the post ID based UUID
     */
    public function testUuidCreatesProductWithPostIdUuidWhenLegacyUuidIsTaken()
    {
        $fallback = $this->fallbackUuid();
        $this->allowLegacyLookup(99);
        $created = Mockery::mock(ProductInterface::class);
        $created->allows('uuid')->andReturn($fallback);
        $this->client->allows('read')->andThrow(new ZettleRestException());
        $this->client->expects('create')->once()->andReturnUsing(
            function (ProductTransferInterface $product) use ($created): ProductInterface {
                $this->assertSame($this->fallbackUuid(), $product->uuid());

                return $created;
            }
        );
        $this->map->expects('createRecord')->with(self::LOCAL_ID, $fallback)->andReturn(true);

        $this->assertSame($fallback, $this->createTestee()->uuid());
    }

    private function allowLegacyLookup($linked): void
    {
        if ($linked instanceof Throwable) {
            $this->map->allows('localId')->with(self::LEGACY_UUID)->andThrow($linked);

            return;
        }

        $this->map->allows('localId')->with(self::LEGACY_UUID)->andReturn($linked);
    }
}
