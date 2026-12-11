<?php

declare(strict_types=1);

use Brain\Monkey\Functions;
use MonkeryTestCase\BrainMonkeyWpTestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\UriInterface;
use Syde\PayPal\PointOfSale\PhpSdk\API\Inventory\Locations;
use Syde\PayPal\PointOfSale\PhpSdk\Builder\BuilderInterface;
use Syde\PayPal\PointOfSale\PhpSdk\DAL\Entity\Location\Location;
use Syde\PayPal\PointOfSale\PhpSdk\DAL\Entity\Location\Type\LocationType;
use Syde\PayPal\PointOfSale\PhpSdk\Exception\BuilderNotFoundException;
use Syde\PayPal\PointOfSale\PhpSdk\Exception\ZettleRestException;
use Syde\PayPal\PointOfSale\PhpSdk\RestClientInterface;

class LocationsTest extends BrainMonkeyWpTestCase
{
    private const TRANSIENT_KEY = 'test_locations_key';
    private const FETCHED_KEY = 'test_locations_key_fetched';
    private const TRANSIENT_EXPIRATION = 3600;

    private $restClient;

    private $sut;

    private array $cache = [];

    private array $storedTransients = [];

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

        $this->cache = [];
        $this->storedTransients = [];

        Functions\when('get_transient')->alias(
            fn (string $key) => $this->cache[$key] ?? false
        );
        Functions\when('set_transient')->alias(
            function (string $key, $value, int $expiration): bool {
                $this->storedTransients[] = [$key, $value, $expiration];

                return true;
            }
        );

        $this->sut = new Locations(
            $uri,
            $this->restClient,
            $builder,
            self::TRANSIENT_KEY,
            self::TRANSIENT_EXPIRATION
        );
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

    private function payloadWrites(): array
    {
        return array_values(
            array_filter(
                $this->storedTransients,
                static fn (array $write): bool => $write[0] === self::TRANSIENT_KEY
            )
        );
    }

    private function fetchedMarkerWrites(): array
    {
        return array_values(
            array_filter(
                $this->storedTransients,
                static fn (array $write): bool => $write[0] === self::FETCHED_KEY
            )
        );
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

    /**
     * GIVEN an inventories response with malformed entries next to valid ones
     * WHEN all locations are fetched with the real Location builder
     * THEN only the valid locations are returned
     * AND no exception escapes
     */
    public function testAllSkipsMalformedEntriesWithRealLocationBuilder(): void
    {
        $factories = require dirname(__DIR__, 5) . '/builders.array.php';
        $locationBuilder = $factories['paypal-pos.sdk.builder.array.' . Location::class](
            Mockery::mock(ContainerInterface::class)
        );
        $builder = new class ($locationBuilder) implements BuilderInterface {
            private BuilderInterface $inner;

            public function __construct(BuilderInterface $inner)
            {
                $this->inner = $inner;
            }

            public function build(string $className, mixed $payload, ?BuilderInterface $builder = null): mixed
            {
                return $this->inner->build($className, $payload, $builder ?? $this);
            }
        };

        $uri = Mockery::mock(UriInterface::class);
        $uri->allows('withPath')->andReturnSelf();
        $uri->allows('__toString')->andReturn('https://inventory.example/v3/inventories');

        $sut = new Locations($uri, $this->restClient, $builder, self::TRANSIENT_KEY, self::TRANSIENT_EXPIRATION);

        $unknownType = $this->payload('in-transit', 'IN_TRANSIT');
        $nullName = $this->payload('nameless', 'BIN');
        $nullName['name'] = null;

        $this->restClient->allows('get')->andReturn(
            [
                $unknownType,
                $this->payload('store', 'STORE', true),
                $nullName,
                $this->payload('sold', 'SOLD'),
            ]
        );

        self::assertSame(
            ['STORE' => 'store', 'SOLD' => 'sold'],
            $this->uuidsByType($sut->all())
        );
    }

    /**
     * GIVEN locations were cached by an earlier lookup
     * WHEN all locations are fetched
     * THEN the PayPal POS API is not called
     * AND the cached locations are returned with the default STORE winning
     */
    public function testAllUsesCachedPayloadsWithoutCallingApi(): void
    {
        $this->cache[self::TRANSIENT_KEY] = [
            $this->payload('store-a', 'STORE', false),
            $this->payload('store-b', 'STORE', true),
            $this->payload('sold', 'SOLD'),
        ];
        $this->restClient->expects('get')->never();

        $result = $this->sut->all();

        self::assertSame(
            ['STORE' => 'store-b', 'SOLD' => 'sold'],
            $this->uuidsByType($result)
        );
        self::assertSame([], $this->storedTransients);
    }

    /**
     * GIVEN no cached locations
     * WHEN all locations are fetched
     * THEN the raw API payload is cached once under the configured key and expiration
     */
    public function testAllCachesRawPayloadOnCacheMiss(): void
    {
        $payloads = [
            $this->payload('store', 'STORE', true),
            $this->payload('sold', 'SOLD'),
        ];
        $this->restClient->allows('get')->andReturn($payloads);

        $this->sut->all();

        self::assertSame(
            [[self::TRANSIENT_KEY, $payloads, self::TRANSIENT_EXPIRATION]],
            $this->payloadWrites()
        );
    }

    /**
     * GIVEN no cached locations
     * WHEN all locations are fetched
     * THEN the fetched marker is set for 300 seconds
     */
    public function testAllMarksFetchOnCacheMiss(): void
    {
        $this->restClient->allows('get')->andReturn([$this->payload('store', 'STORE', true)]);

        $this->sut->all();

        self::assertSame([[self::FETCHED_KEY, 1, 300]], $this->fetchedMarkerWrites());
    }

    /**
     * GIVEN no cached locations and a failing PayPal POS API
     * WHEN all locations are fetched
     * THEN the fetched marker is still set for 300 seconds
     */
    public function testAllMarksFetchEvenWhenRequestFails(): void
    {
        $this->restClient->allows('get')->andThrow(new ZettleRestException('API down', 500));

        try {
            $this->sut->all();
        } catch (ZettleRestException $exception) {
        }

        self::assertSame([[self::FETCHED_KEY, 1, 300]], $this->fetchedMarkerWrites());
    }

    /**
     * GIVEN cached locations and no recent fetch
     * WHEN the locations are refetched
     * THEN the API is called despite the valid cache
     * AND the cached payloads are replaced
     * AND the new default STORE is returned
     * AND the fetched marker is set for 300 seconds
     */
    public function testRefetchReplacesCacheWhenNothingWasFetchedRecently(): void
    {
        $this->cache[self::TRANSIENT_KEY] = [$this->payload('store-old', 'STORE', true)];
        $fresh = [
            $this->payload('store-old', 'STORE', false),
            $this->payload('store-new', 'STORE', true),
        ];
        $this->restClient->expects('get')
            ->with('https://inventory.example/v3/inventories', [])
            ->andReturn($fresh);

        $result = $this->sut->refetch();

        self::assertSame(['STORE' => 'store-new'], $this->uuidsByType($result));
        self::assertSame(
            [[self::TRANSIENT_KEY, $fresh, self::TRANSIENT_EXPIRATION]],
            $this->payloadWrites()
        );
        self::assertSame([[self::FETCHED_KEY, 1, 300]], $this->fetchedMarkerWrites());
    }

    /**
     * GIVEN cached locations and a fetch within the last 300 seconds
     * WHEN the locations are refetched
     * THEN the API is not called
     * AND the cached locations are returned
     */
    public function testRefetchWithinIntervalReturnsCachedLocationsWithoutCallingApi(): void
    {
        $this->cache[self::FETCHED_KEY] = 1;
        $this->cache[self::TRANSIENT_KEY] = [
            $this->payload('store', 'STORE', true),
            $this->payload('sold', 'SOLD'),
        ];
        $this->restClient->expects('get')->never();

        $result = $this->sut->refetch();

        self::assertSame(['STORE' => 'store', 'SOLD' => 'sold'], $this->uuidsByType($result));
        self::assertSame([], $this->storedTransients);
    }

    /**
     * GIVEN cached locations, no recent fetch and a failing PayPal POS API
     * WHEN the locations are refetched
     * THEN the cached locations are returned
     * AND the cache is left untouched
     * AND the fetched marker is set for 300 seconds
     */
    public function testRefetchReturnsCachedLocationsWhenRequestFails(): void
    {
        $this->cache[self::TRANSIENT_KEY] = [$this->payload('store', 'STORE', true)];
        $this->restClient->allows('get')->andThrow(new ZettleRestException('API down', 500));

        $result = $this->sut->refetch();

        self::assertSame(['STORE' => 'store'], $this->uuidsByType($result));
        self::assertSame([], $this->payloadWrites());
        self::assertSame([[self::FETCHED_KEY, 1, 300]], $this->fetchedMarkerWrites());
    }

    /**
     * GIVEN nothing cached, no recent fetch and a failing PayPal POS API
     * WHEN the locations are refetched
     * THEN no locations are returned
     * AND no exception escapes
     */
    public function testRefetchReturnsNoLocationsWhenRequestFailsAndNothingIsCached(): void
    {
        $this->restClient->allows('get')->andThrow(new ZettleRestException('API down', 500));

        self::assertSame([], $this->sut->refetch());
        self::assertSame([], $this->payloadWrites());
    }

    /**
     * GIVEN cached locations, no recent fetch and a response without any buildable location
     * WHEN the locations are refetched
     * THEN the cached locations are returned
     * AND the cache is left untouched
     *
     * @dataProvider unusableResultProvider
     */
    public function testRefetchKeepsCacheWhenResponseHasNoBuildableLocation(array $payloads): void
    {
        $this->cache[self::TRANSIENT_KEY] = [$this->payload('store', 'STORE', true)];
        $this->restClient->allows('get')->andReturn($payloads);

        $result = $this->sut->refetch();

        self::assertSame(['STORE' => 'store'], $this->uuidsByType($result));
        self::assertSame([], $this->payloadWrites());
    }

    /**
     * GIVEN no cached locations and an API result without any usable location
     * WHEN all locations are fetched
     * THEN nothing is cached
     *
     * @dataProvider unusableResultProvider
     */
    public function testAllDoesNotCacheWhenNoLocationCanBeBuilt(array $payloads): void
    {
        $this->restClient->allows('get')->andReturn($payloads);

        $result = $this->sut->all();

        self::assertSame([], $result);
        self::assertSame([], $this->payloadWrites());
    }

    public function unusableResultProvider(): array
    {
        $broken = $this->payload('broken', 'STORE', true);
        $broken['unbuildable'] = true;

        return [
            'empty result' => [[]],
            'only unbuildable entries' => [[$broken]],
        ];
    }

    /**
     * GIVEN no cached locations and a failing PayPal POS API
     * WHEN all locations are fetched
     * THEN the REST exception propagates
     * AND nothing is cached
     */
    public function testAllPropagatesRestExceptionWithoutCaching(): void
    {
        $this->restClient->allows('get')->andThrow(new ZettleRestException('API down', 500));

        try {
            $this->sut->all();
            self::fail('Expected ZettleRestException was not thrown.');
        } catch (ZettleRestException $exception) {
            self::assertSame('API down', $exception->getMessage());
        }

        self::assertSame([], $this->payloadWrites());
    }
}
