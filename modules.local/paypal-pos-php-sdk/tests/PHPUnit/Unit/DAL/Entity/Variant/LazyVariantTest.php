<?php
declare(strict_types=1);

use MonkeryTestCase\BrainMonkeyWpTestCase;
use Syde\PayPal\PointOfSale\PhpSdk\DAL\Entity\Variant\LazyVariant;
use Syde\PayPal\PointOfSale\PhpSdk\DAL\Entity\Variant\StockQuantityAwareInterface;
use Syde\PayPal\PointOfSale\PhpSdk\DAL\Entity\Variant\VariantTransferInterface;
use Syde\PayPal\PointOfSale\PhpSdk\Exception\IdNotFoundException;
use Syde\PayPal\PointOfSale\PhpSdk\Map\InMemoryMap;
use Syde\PayPal\PointOfSale\PhpSdk\Uuid\Uuid;

use function Brain\Monkey\Functions\when;

class LazyVariantTest extends BrainMonkeyWpTestCase
{
    private const LOCAL_ID = 5;
    private const LEGACY_UUID = 'legacy-uuid';

    private string $baseUuid = self::LEGACY_UUID;
    private $base;

    protected function setUp(): void
    {
        parent::setUp();
        when('home_url')->justReturn('https://foo.bar');
        when('esc_html')->returnArg();

        $this->baseUuid = self::LEGACY_UUID;
        $this->base = Mockery::mock(VariantTransferInterface::class, StockQuantityAwareInterface::class);
        $this->base->allows('uuid')->andReturnUsing(fn (): string => $this->baseUuid);
        $this->base->allows('setUuid')->andReturnUsing(function (string $uuid): void {
            $this->baseUuid = $uuid;
        });
    }

    /**
     * GIVEN the ID map already has a record for the variant
     * WHEN the UUID is requested
     * THEN the mapped UUID is used and no further record is created
     */
    public function testUuidUsesMappedUuid()
    {
        $map = new InMemoryMap([self::LOCAL_ID => 'mapped-uuid']);

        $uuid = (new LazyVariant(self::LOCAL_ID, $this->base, $map))->uuid();

        $this->assertSame('mapped-uuid', $uuid);
        $this->assertSame(['mapped-uuid'], $map->remoteIds(self::LOCAL_ID));
    }

    /**
     * GIVEN the legacy UUID is not linked to any other variant
     * WHEN the UUID is requested
     * THEN the legacy UUID is kept and recorded in the ID map
     */
    public function testUuidKeepsLegacyUuidWhenItIsFree()
    {
        $map = new InMemoryMap([1 => 'unrelated-uuid']);

        $uuid = (new LazyVariant(self::LOCAL_ID, $this->base, $map))->uuid();

        $this->assertSame(self::LEGACY_UUID, $uuid);
        $this->assertSame([self::LEGACY_UUID], $map->remoteIds(self::LOCAL_ID));
    }

    /**
     * GIVEN the remote product has both this variant's fallback UUID and its legacy UUID
     * WHEN the variant is linked to the remote variants
     * THEN the fallback UUID is linked and persisted
     */
    public function testLinkToRemoteVariantPrefersFallbackUuid()
    {
        $map = new InMemoryMap();
        $fallback = (string) Uuid::fromPostId(self::LOCAL_ID);
        $testee = new LazyVariant(self::LOCAL_ID, $this->base, $map);

        $testee->linkToRemoteVariant([self::LEGACY_UUID, $fallback]);

        $this->assertSame([$fallback], $map->remoteIds(self::LOCAL_ID));
        $this->assertSame($fallback, $testee->uuid());
        $this->assertSame([$fallback], $map->remoteIds(self::LOCAL_ID));
    }

    /**
     * GIVEN only the free legacy UUID exists on the remote product
     * WHEN the variant is linked to the remote variants
     * THEN the legacy UUID is linked
     */
    public function testLinkToRemoteVariantLinksFreeLegacyUuid()
    {
        $map = new InMemoryMap();
        $testee = new LazyVariant(self::LOCAL_ID, $this->base, $map);

        $testee->linkToRemoteVariant([self::LEGACY_UUID]);

        $this->assertSame([self::LEGACY_UUID], $map->remoteIds(self::LOCAL_ID));
        $this->assertSame(self::LEGACY_UUID, $testee->uuid());
    }

    /**
     * GIVEN the legacy UUID exists on the remote product but belongs to another variant
     * WHEN the variant is linked to the remote variants
     * THEN nothing is linked
     * AND a later uuid() falls back to the post ID based UUID
     */
    public function testLinkToRemoteVariantSkipsLegacyUuidOfAnotherVariant()
    {
        $map = new InMemoryMap([1 => self::LEGACY_UUID]);
        $testee = new LazyVariant(self::LOCAL_ID, $this->base, $map);

        $testee->linkToRemoteVariant([self::LEGACY_UUID]);

        $this->assertSame([1 => self::LEGACY_UUID], $this->linkedUuids($map, [1, self::LOCAL_ID]));
        $this->assertSame((string) Uuid::fromPostId(self::LOCAL_ID), $testee->uuid());
    }

    /**
     * GIVEN neither of the variant's UUIDs exist on the remote product
     * WHEN the variant is linked to the remote variants
     * THEN nothing is linked
     * AND a later uuid() keeps the legacy UUID as before
     */
    public function testLinkToRemoteVariantDoesNothingWhenNoUuidMatches()
    {
        $map = new InMemoryMap();
        $testee = new LazyVariant(self::LOCAL_ID, $this->base, $map);

        $testee->linkToRemoteVariant(['unrelated']);

        $this->assertSame([], $this->linkedUuids($map, [self::LOCAL_ID]));
        $this->assertSame(self::LEGACY_UUID, $testee->uuid());
    }

    /**
     * GIVEN the map already has a record for the variant
     * WHEN the variant is linked to the remote variants
     * THEN the existing record stays untouched
     */
    public function testLinkToRemoteVariantKeepsExistingRecord()
    {
        $map = new InMemoryMap([self::LOCAL_ID => 'mapped-uuid']);
        $testee = new LazyVariant(self::LOCAL_ID, $this->base, $map);

        $testee->linkToRemoteVariant([self::LEGACY_UUID]);

        $this->assertSame(['mapped-uuid'], $map->remoteIds(self::LOCAL_ID));
    }

    /**
     * GIVEN the variant already persisted its UUID
     * WHEN the variant is linked to the remote variants
     * THEN its UUID does not change
     */
    public function testLinkToRemoteVariantKeepsPersistedUuid()
    {
        $map = new InMemoryMap();
        $testee = new LazyVariant(self::LOCAL_ID, $this->base, $map);
        $testee->uuid();

        $testee->linkToRemoteVariant([(string) Uuid::fromPostId(self::LOCAL_ID)]);

        $this->assertSame(self::LEGACY_UUID, $testee->uuid());
        $this->assertSame([self::LEGACY_UUID], $map->remoteIds(self::LOCAL_ID));
    }

    private function linkedUuids(InMemoryMap $map, array $localIds): array
    {
        $linked = [];
        foreach ($localIds as $localId) {
            try {
                $linked[$localId] = $map->remoteId($localId);
            } catch (IdNotFoundException $exception) {
            }
        }

        return $linked;
    }

    public function takenLegacyUuidProvider(): array
    {
        return [
            'legacy uuid is linked to another variant' => [[1 => 'legacy-uuid']],
            'legacy uuid is linked to several variants' => [[1 => 'legacy-uuid', 2 => ['legacy-uuid']]],
        ];
    }

    /**
     * GIVEN the legacy UUID is already linked to other variants
     * WHEN the UUID is requested
     * THEN the post ID based UUID is used and recorded in the ID map
     *
     * @dataProvider takenLegacyUuidProvider
     */
    public function testUuidFallsBackToPostIdUuidWhenLegacyUuidIsTaken(array $seed)
    {
        $map = new InMemoryMap($seed);
        $fallback = (string) Uuid::fromPostId(self::LOCAL_ID);

        $uuid = (new LazyVariant(self::LOCAL_ID, $this->base, $map))->uuid();

        $this->assertSame($fallback, $uuid);
        $this->assertSame([$fallback], $map->remoteIds(self::LOCAL_ID));
    }
}
