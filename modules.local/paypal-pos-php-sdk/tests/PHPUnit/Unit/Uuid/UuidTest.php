<?php

declare(strict_types=1);

use Syde\PayPal\PointOfSale\PhpSdk\Uuid\Uuid;
use MonkeryTestCase\BrainMonkeyWpTestCase;
use function Brain\Monkey\Functions\expect;

class UuidTest extends BrainMonkeyWpTestCase
{

    /**
     * @dataProvider defaultTestData
     */
    public function testUuid($timestamp, $id, $homeUrl)
    {
        expect('home_url')->andReturn($homeUrl);
        $dateTime = new DateTime($timestamp);
        $wcProduct = Mockery::mock(WC_Product::class);
        $wcProduct->shouldReceive('get_date_created')->andReturn($dateTime);
        $wcProduct->shouldReceive('get_id')->andReturn($id);
        $testee = Uuid::fromWcProduct($wcProduct);
        $this->assertTrue(uuid_is_valid((string) $testee));
        $secondInstance = Uuid::fromWcProduct($wcProduct);
        $this->assertSame((string) $testee, (string) $secondInstance);
    }

    /**
     * GIVEN a post ID
     * WHEN a UUID is created from it
     * THEN it is a valid, deterministic version 1 UUID with clock sequence 1
     */
    public function testFromPostIdCreatesValidDeterministicUuid()
    {
        expect('home_url')->andReturn('https://foo.bar');

        $first = (string) Uuid::fromPostId(4375);
        $second = (string) Uuid::fromPostId(4375);

        $this->assertTrue(uuid_is_valid($first));
        $this->assertSame($first, $second);
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-1[0-9a-f]{3}-8001-[0-9a-f]{12}$/',
            $first
        );
    }

    /**
     * GIVEN two different post IDs
     * WHEN UUIDs are created from them
     * THEN the UUIDs differ
     */
    public function testFromPostIdDiffersForDifferentPostIds()
    {
        expect('home_url')->andReturn('https://foo.bar');

        $this->assertNotSame(
            (string) Uuid::fromPostId(4375),
            (string) Uuid::fromPostId(4376)
        );
    }

    /**
     * GIVEN a WooCommerce product
     * WHEN a UUID is created from it
     * THEN it keeps clock sequence 0, so it never equals a post ID based UUID
     */
    public function testFromWcProductKeepsLegacyClockSequence()
    {
        expect('home_url')->andReturn('https://foo.bar');
        $product = $this->createSimpleProduct(100, '2020-10-28 07:55:29');

        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-1[0-9a-f]{3}-8000-[0-9a-f]{12}$/',
            (string) Uuid::fromWcProduct($product)
        );
    }

    /**
     * GIVEN two simple products where the later ID was created one second earlier
     * WHEN legacy and post ID based UUIDs are created
     * THEN the legacy UUIDs collide
     * AND the post ID based UUIDs stay different
     */
    public function testFromPostIdAvoidsCollisionOfLegacyUuids()
    {
        expect('home_url')->andReturn('https://foo.bar');
        $productA = $this->createSimpleProduct(100, '2020-10-28 07:55:29');
        $productB = $this->createSimpleProduct(101, '2020-10-28 07:55:28');

        $this->assertSame(
            (string) Uuid::fromWcProduct($productA),
            (string) Uuid::fromWcProduct($productB)
        );
        $this->assertNotSame(
            (string) Uuid::fromPostId(100),
            (string) Uuid::fromPostId(101)
        );
    }

    private function createSimpleProduct(int $id, string $created): WC_Product_Simple
    {
        $product = Mockery::mock(WC_Product_Simple::class);
        $product->shouldReceive('get_date_created')->andReturn(new DateTime($created, new DateTimeZone('UTC')));
        $product->shouldReceive('get_id')->andReturn($id);

        return $product;
    }

    public function defaultTestData()
    {
        yield '1' => [
            '2020-10-28 07:55:29',
            42,
            'https://foo.bar',
        ];
        yield '2' => [
            '2020-10-28 07:55:29',
            999,
            'https://somethingreallyreallyreallylong.itevenhasasubdomain.bar/abcdefghijklmnopqrstuvwxyz',
        ];
    }
}
