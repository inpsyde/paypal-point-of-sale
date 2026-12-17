<?php

declare(strict_types=1);

use MonkeryTestCase\BrainMonkeyWpTestCase;
use Psr\Container\ContainerInterface;
use Syde\PayPal\PointOfSale\PhpSdk\Builder\BuilderInterface;
use Syde\PayPal\PointOfSale\PhpSdk\DAL\Entity\Location\Location;
use Syde\PayPal\PointOfSale\PhpSdk\DAL\Entity\Location\Type\LocationType;
use Syde\PayPal\PointOfSale\PhpSdk\Exception\InvalidBuilderPayloadException;

class LocationBuilderTest extends BrainMonkeyWpTestCase
{
    private BuilderInterface $sut;

    private BuilderInterface $rootBuilder;

    protected function setUp(): void
    {
        parent::setUp();

        $factories = require dirname(__DIR__, 4) . '/builders.array.php';
        $factory = $factories['paypal-pos.sdk.builder.array.' . Location::class];

        $this->sut = $factory(Mockery::mock(ContainerInterface::class));
        $this->rootBuilder = Mockery::mock(BuilderInterface::class);
    }

    private function validPayload(array $overrides = []): array
    {
        return array_merge(
            [
                'inventoryUuid' => 'store-uuid',
                'inventoryType' => 'STORE',
                'name' => 'Main store',
                'description' => 'The shop around the corner',
                'defaultInventory' => true,
            ],
            $overrides
        );
    }

    /**
     * GIVEN a complete inventory payload of the default STORE location
     * WHEN the Location is built
     * THEN uuid, type, name, description and default flag are taken from the payload
     */
    public function testBuildsLocationFromValidPayload(): void
    {
        $location = $this->sut->build(Location::class, $this->validPayload(), $this->rootBuilder);

        self::assertSame('store-uuid', $location->uuid());
        self::assertEquals(LocationType::store(), $location->type());
        self::assertSame('Main store', $location->name());
        self::assertSame('The shop around the corner', $location->description());
        self::assertTrue($location->isDefault());
    }

    /**
     * GIVEN an inventory payload of each valid type
     * WHEN the Location is built
     * THEN the matching location type is used
     *
     * @dataProvider validTypeProvider
     */
    public function testBuildsLocationOfEveryValidType(string $type, LocationType $expected): void
    {
        $location = $this->sut->build(
            Location::class,
            $this->validPayload(['inventoryType' => $type]),
            $this->rootBuilder
        );

        self::assertEquals($expected, $location->type());
    }

    public function validTypeProvider(): array
    {
        return [
            'supplier' => ['SUPPLIER', LocationType::supplier()],
            'store' => ['STORE', LocationType::store()],
            'sold' => ['SOLD', LocationType::sold()],
            'bin' => ['BIN', LocationType::bin()],
        ];
    }

    /**
     * GIVEN an inventory payload without defaultInventory, or with it set to false
     * WHEN the Location is built
     * THEN the location is not the default one
     *
     * @dataProvider notDefaultProvider
     */
    public function testBuildsNonDefaultLocation(array $overrides, array $removeKeys): void
    {
        $payload = array_diff_key($this->validPayload($overrides), array_flip($removeKeys));

        $location = $this->sut->build(Location::class, $payload, $this->rootBuilder);

        self::assertFalse($location->isDefault());
    }

    public function notDefaultProvider(): array
    {
        return [
            'flag missing' => [[], ['defaultInventory']],
            'flag false' => [['defaultInventory' => false], []],
        ];
    }

    /**
     * GIVEN an inventory payload without or with a null description
     * WHEN the Location is built
     * THEN the location has no description
     *
     * @dataProvider missingDescriptionProvider
     */
    public function testBuildsLocationWithoutDescription(array $overrides, array $removeKeys): void
    {
        $payload = array_diff_key($this->validPayload($overrides), array_flip($removeKeys));

        $location = $this->sut->build(Location::class, $payload, $this->rootBuilder);

        self::assertNull($location->description());
        self::assertSame('store-uuid', $location->uuid());
    }

    public function missingDescriptionProvider(): array
    {
        return [
            'description missing' => [[], ['description']],
            'description null' => [['description' => null], []],
        ];
    }

    /**
     * GIVEN a malformed inventory payload
     * WHEN the Location is built
     * THEN a builder exception is thrown instead of a type error
     *
     * @dataProvider invalidPayloadProvider
     */
    public function testRejectsMalformedPayloadWithBuilderException(array $overrides, array $removeKeys): void
    {
        $payload = array_diff_key($this->validPayload($overrides), array_flip($removeKeys));

        $this->expectException(InvalidBuilderPayloadException::class);

        $this->sut->build(Location::class, $payload, $this->rootBuilder);
    }

    public function invalidPayloadProvider(): array
    {
        return [
            'unknown inventory type' => [['inventoryType' => 'IN_TRANSIT'], []],
            'lowercase inventory type' => [['inventoryType' => 'store'], []],
            'missing inventory type' => [[], ['inventoryType']],
            'missing uuid' => [[], ['inventoryUuid']],
            'null uuid' => [['inventoryUuid' => null], []],
            'null name' => [['name' => null], []],
            'missing name' => [[], ['name']],
            'integer name' => [['name' => 42], []],
            'integer description' => [['description' => 7], []],
        ];
    }
}
