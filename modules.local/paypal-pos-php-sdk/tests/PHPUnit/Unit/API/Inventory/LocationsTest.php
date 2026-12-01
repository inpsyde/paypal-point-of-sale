<?php

declare(strict_types=1);

use MonkeryTestCase\BrainMonkeyWpTestCase;
use Psr\Http\Message\UriInterface;
use Syde\PayPal\PointOfSale\PhpSdk\API\Inventory\Locations;
use Syde\PayPal\PointOfSale\PhpSdk\Builder\BuilderInterface;
use Syde\PayPal\PointOfSale\PhpSdk\DAL\Entity\Location\Location;
use Syde\PayPal\PointOfSale\PhpSdk\DAL\Entity\Location\Type\LocationType;
use Syde\PayPal\PointOfSale\PhpSdk\Exception\BuilderNotFoundException;
use Syde\PayPal\PointOfSale\PhpSdk\RestClientInterface;

class LocationsTest extends BrainMonkeyWpTestCase
{
    private $restClient;

    private $sut;

    protected function setUp(): void
    {
        parent::setUp();

        $uri = Mockery::mock(UriInterface::class);
        $uri->allows('withPath')->with('/v3/inventories')->andReturnSelf();
        $uri->allows('__toString')->andReturn('https://inventory.example/v3/inventories');

        $this->restClient = Mockery::mock(RestClientInterface::class);

        $builder = Mockery::mock(BuilderInterface::class);
        $builder->allows('build')->andReturnUsing(
            static function (string $className, array $payload): Location {
                if (isset($payload['unbuildable'])) {
                    throw new BuilderNotFoundException('Cannot build location.');
                }

                return new Location(
                    $payload['inventoryUuid'],
                    LocationType::get($payload['inventoryType']),
                    $payload['name'],
                    null,
                    $payload['defaultInventory'] ?? null
                );
            }
        );

        $this->sut = new Locations($uri, $this->restClient, $builder);
    }

    private function payload(string $uuid, string $type, ?bool $default = null): array
    {
        $payload = [
            'inventoryUuid' => $uuid,
            'inventoryType' => $type,
            'name' => $uuid,
        ];

        if ($default !== null) {
            $payload['defaultInventory'] = $default;
        }

        return $payload;
    }

    private function uuidsByType(array $locations): array
    {
        return array_map(static fn (Location $location): string => $location->uuid(), $locations);
    }

    /**
     * GIVEN several locations of the same type
     * WHEN all locations are fetched
     * THEN the default location wins, or the first listed one when none is default
     *
     * @dataProvider duplicateStoreProvider
     */
    public function testAllPicksOneLocationPerType(array $payloads, string $expectedUuid): void
    {
        $this->restClient->expects('get')
            ->with('https://inventory.example/v3/inventories', [])
            ->andReturn($payloads);

        $result = $this->sut->all();

        self::assertSame(['STORE' => $expectedUuid], $this->uuidsByType($result));
    }

    public function duplicateStoreProvider(): array
    {
        return [
            'default listed second wins' => [
                [
                    $this->payload('store-a', 'STORE', false),
                    $this->payload('store-b', 'STORE', true),
                ],
                'store-b',
            ],
            'default listed first stays' => [
                [
                    $this->payload('store-a', 'STORE', true),
                    $this->payload('store-b', 'STORE', false),
                ],
                'store-a',
            ],
            'no default flags: first listed wins' => [
                [
                    $this->payload('store-a', 'STORE'),
                    $this->payload('store-b', 'STORE'),
                    $this->payload('store-c', 'STORE'),
                ],
                'store-a',
            ],
            'default among three listed last' => [
                [
                    $this->payload('store-a', 'STORE', false),
                    $this->payload('store-b', 'STORE', false),
                    $this->payload('store-c', 'STORE', true),
                ],
                'store-c',
            ],
        ];
    }

    /**
     * GIVEN one location of each type
     * WHEN all locations are fetched
     * THEN they are keyed by their type
     */
    public function testAllKeysLocationsByType(): void
    {
        $this->restClient->allows('get')->andReturn(
            [
                $this->payload('store', 'STORE', true),
                $this->payload('sold', 'SOLD'),
                $this->payload('supplier', 'SUPPLIER'),
                $this->payload('bin', 'BIN'),
            ]
        );

        self::assertSame(
            [
                'STORE' => 'store',
                'SOLD' => 'sold',
                'SUPPLIER' => 'supplier',
                'BIN' => 'bin',
            ],
            $this->uuidsByType($this->sut->all())
        );
    }

    /**
     * GIVEN one location entry that cannot be built
     * WHEN all locations are fetched
     * THEN that entry is skipped
     * AND the remaining locations are returned
     */
    public function testAllSkipsLocationThatCannotBeBuilt(): void
    {
        $broken = $this->payload('broken', 'STORE', true);
        $broken['unbuildable'] = true;

        $this->restClient->allows('get')->andReturn(
            [
                $broken,
                $this->payload('store', 'STORE'),
                $this->payload('sold', 'SOLD'),
            ]
        );

        self::assertSame(
            ['STORE' => 'store', 'SOLD' => 'sold'],
            $this->uuidsByType($this->sut->all())
        );
    }
}
