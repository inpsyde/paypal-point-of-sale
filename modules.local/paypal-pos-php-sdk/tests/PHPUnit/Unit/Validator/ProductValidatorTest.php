<?php

declare(strict_types=1);

use MonkeryTestCase\BrainMonkeyWpTestCase;
use Syde\PayPal\PointOfSale\PhpSdk\DAL\Entity\Product\ProductInterface;
use Syde\PayPal\PointOfSale\PhpSdk\DAL\Entity\Variant\VariantCollection;
use Syde\PayPal\PointOfSale\PhpSdk\DAL\Entity\Variant\VariantInterface;
use Syde\PayPal\PointOfSale\PhpSdk\Exception\Validator\MaximumProductNameLengthException;
use Syde\PayPal\PointOfSale\PhpSdk\Exception\Validator\MinimumProductNameLengthException;
use Syde\PayPal\PointOfSale\PhpSdk\Validator\ProductValidator;

use function Brain\Monkey\Functions\when;

class ProductValidatorTest extends BrainMonkeyWpTestCase
{
    private ProductValidator $sut;

    protected function setUp(): void
    {
        parent::setUp();

        when('esc_html')->returnArg();

        $this->sut = new ProductValidator();
    }

    /**
     * GIVEN a product with a variant and a name of exactly the maximum length
     * WHEN the product is validated
     * THEN it passes
     *
     * @dataProvider namesWithinLimitProvider
     */
    public function testValidatePassesWhenNameIsWithinLimit(string $name): void
    {
        self::assertSame(256, mb_strlen($name));
        self::assertTrue($this->sut->validate($this->productNamed($name)));
    }

    /**
     * GIVEN a product whose name is one character over the maximum length
     * WHEN the product is validated
     * THEN a too-long-name exception is thrown
     * AND its error code is too-long-product-name
     */
    public function testValidateRejectsNameOneCharacterOverLimit(): void
    {
        try {
            $this->sut->validate($this->productNamed(str_repeat('a', 257)));
            self::fail('Expected MaximumProductNameLengthException was not thrown.');
        } catch (MaximumProductNameLengthException $exception) {
            self::assertSame(['too-long-product-name'], $exception->errorCodes());
        }
    }

    /**
     * GIVEN a product with an empty name
     * WHEN the product is validated
     * THEN a too-short-name exception is thrown
     * AND its error code is too-short-product-name
     */
    public function testValidateRejectsEmptyName(): void
    {
        try {
            $this->sut->validate($this->productNamed(''));
            self::fail('Expected MinimumProductNameLengthException was not thrown.');
        } catch (MinimumProductNameLengthException $exception) {
            self::assertSame(['too-short-product-name'], $exception->errorCodes());
        }
    }

    /**
     * GIVEN a product with a variant and a one-character name, the minimum length
     * WHEN the product is validated
     * THEN it passes
     */
    public function testValidatePassesWhenNameHasMinimumLength(): void
    {
        self::assertTrue($this->sut->validate($this->productNamed('a')));
    }

    public function namesWithinLimitProvider(): array
    {
        return [
            'ascii name of exactly 256 characters' => [str_repeat('a', 256)],
            'multibyte name of 256 characters (512 bytes)' => [str_repeat('ä', 256)],
        ];
    }

    private function productNamed(string $name): ProductInterface
    {
        $variant = Mockery::mock(VariantInterface::class);

        $product = Mockery::mock(ProductInterface::class);
        $product->allows('name')->andReturn($name);
        $product->allows('variants')->andReturn(new VariantCollection($variant));

        return $product;
    }
}
