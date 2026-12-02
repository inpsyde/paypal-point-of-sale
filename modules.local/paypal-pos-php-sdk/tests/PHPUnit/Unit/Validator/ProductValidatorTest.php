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
     * GIVEN a product with a variant and a name of exactly 256 UTF-16 code units
     * WHEN the product is validated
     * THEN it passes
     *
     * @dataProvider namesWithinLimitProvider
     */
    public function testValidatePassesWhenNameIsWithinLimit(string $name): void
    {
        self::assertSame(256, $this->utf16Length($name));
        self::assertTrue($this->sut->validate($this->productNamed($name)));
    }

    /**
     * GIVEN a product whose name is over 256 UTF-16 code units
     * WHEN the product is validated
     * THEN a too-long-name exception is thrown
     * AND its error code is too-long-product-name
     *
     * @dataProvider namesOverLimitProvider
     */
    public function testValidateRejectsNameOverLimit(string $name): void
    {
        try {
            $this->sut->validate($this->productNamed($name));
            self::fail('Expected MaximumProductNameLengthException was not thrown.');
        } catch (MaximumProductNameLengthException $exception) {
            self::assertSame(['too-long-product-name'], $exception->errorCodes());
        }
    }

    /**
     * GIVEN a product whose name is over 256 UTF-16 code units
     * WHEN the product is validated
     * THEN the exception message states the length in characters when every character is one UTF-16 code unit
     * AND it states the length in UTF-16 code units, not in characters, when the name contains characters of several units
     *
     * @dataProvider overLimitMessageProvider
     */
    public function testValidateExplainsTooLongNameInMessage(
        string $name,
        string $expectedFragment,
        string $unexpectedFragment
    ): void {
        try {
            $this->sut->validate($this->productNamed($name));
            self::fail('Expected MaximumProductNameLengthException was not thrown.');
        } catch (MaximumProductNameLengthException $exception) {
            self::assertStringContainsString($expectedFragment, $exception->getMessage());
            self::assertStringNotContainsString($unexpectedFragment, $exception->getMessage());
        }
    }

    /**
     * GIVEN a product with an empty name
     * WHEN the product is validated
     * THEN the exception message says the product name is empty
     */
    public function testValidateExplainsEmptyNameInMessage(): void
    {
        try {
            $this->sut->validate($this->productNamed(''));
            self::fail('Expected MinimumProductNameLengthException was not thrown.');
        } catch (MinimumProductNameLengthException $exception) {
            self::assertSame('The product name is empty.', $exception->getMessage());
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
            'emoji name of 128 characters (256 UTF-16 units)' => [str_repeat('😀', 128)],
        ];
    }

    public function namesOverLimitProvider(): array
    {
        return [
            'ascii name of 257 characters' => [str_repeat('a', 257)],
            'emoji name of 129 characters (258 UTF-16 units)' => [str_repeat('😀', 129)],
            'family emoji name of 24 emoji (264 UTF-16 units)' => [$this->familyEmojiRepeated(24)],
        ];
    }

    public function overLimitMessageProvider(): array
    {
        return [
            'ascii name states characters and omits UTF-16' => [
                str_repeat('a', 257),
                '257 characters long',
                'UTF-16',
            ],
            'emoji name states UTF-16 units instead of code points' => [
                str_repeat('😀', 129),
                '258 UTF-16 code units long',
                '129 characters',
            ],
            'family emoji name states UTF-16 units instead of code points' => [
                $this->familyEmojiRepeated(24),
                '264 UTF-16 code units long',
                '168 characters',
            ],
        ];
    }

    private function familyEmojiRepeated(int $times): string
    {
        $family = "\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}\u{200D}\u{1F466}";

        return str_repeat($family, $times);
    }

    private function utf16Length(string $name): int
    {
        return intdiv(strlen(mb_convert_encoding($name, 'UTF-16LE', 'UTF-8')), 2);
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
