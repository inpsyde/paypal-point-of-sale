<?php
declare(strict_types=1);

use MonkeryTestCase\BrainMonkeyWpTestCase;
use Syde\PayPal\PointOfSale\PhpSdk\DAL\Entity\Variant\LazyVariant;
use Syde\PayPal\PointOfSale\PhpSdk\DAL\Entity\Variant\StockQuantityAwareInterface;
use Syde\PayPal\PointOfSale\PhpSdk\DAL\Entity\Variant\VariantTransferInterface;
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
