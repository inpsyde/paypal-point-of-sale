<?php

declare(strict_types=1);

namespace Syde\PayPal\PointOfSale\Tests\Unit;

use Mockery;
use Psr\Container\ContainerInterface;
use Syde\PayPal\PointOfSale\PhpSdk\Map\InMemoryMap;
use Syde\PayPal\PointOfSale\PhpSdk\Map\WpdbMap;
use Syde\PayPal\PointOfSale\Test\MonkeryTestCase;

class LocalIdGroupsSharingRemoteIdTest extends MonkeryTestCase
{
    /**
     * GIVEN the product and variant maps list local IDs that share a remote ID
     * WHEN the groups service is resolved
     * THEN it returns each group of sorted local IDs once
     *
     * @dataProvider groupsProvider
     */
    public function testGroupsAreSortedAndUnique(array $productMapGroups, array $variantMapGroups, array $expected): void
    {
        $productMap = Mockery::mock(WpdbMap::class);
        $productMap->allows('localIdsSharingRemoteId')->andReturn($productMapGroups);
        $variantMap = Mockery::mock(WpdbMap::class);
        $variantMap->allows('localIdsSharingRemoteId')->andReturn($variantMapGroups);

        self::assertSame($expected, $this->groups($productMap, $variantMap));
    }

    public function groupsProvider(): array
    {
        return [
            'simple pair in both maps appears once' => [
                ['u1' => [11, 10]],
                ['u1' => [10, 11], 'u2' => [30, 20]],
                [[10, 11], [20, 30]],
            ],
            'no shared links' => [[], [], []],
        ];
    }

    /**
     * GIVEN the product map service is not a database map
     * WHEN the groups service is resolved
     * THEN only the groups of the database map are returned
     */
    public function testMapThatIsNotDatabaseMapIsSkipped(): void
    {
        $variantMap = Mockery::mock(WpdbMap::class);
        $variantMap->allows('localIdsSharingRemoteId')->andReturn(['u2' => [21, 20]]);

        self::assertSame([[20, 21]], $this->groups(new InMemoryMap(), $variantMap));
    }

    private function groups(object $productMap, object $variantMap): array
    {
        $services = require dirname(__DIR__, 3) . '/src/services.php';

        $container = Mockery::mock(ContainerInterface::class);
        $container->allows('get')->with('paypal-pos.sdk.id-map.product')->andReturn($productMap);
        $container->allows('get')->with('paypal-pos.sdk.id-map.variant')->andReturn($variantMap);

        return $services['paypal-pos.id-map.local-id-groups-sharing-remote-id']($container);
    }
}
