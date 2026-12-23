<?php

declare(strict_types=1);

use MonkeryTestCase\BrainMonkeyWpTestCase;
use Syde\PayPal\PointOfSale\PhpSdk\Builder\AttributeFormatterTrait;

use function Brain\Monkey\Functions\when;

class AttributeFormatterTraitTest extends BrainMonkeyWpTestCase
{
    private object $sut;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sut = new class {
            use AttributeFormatterTrait;

            public function name($attribute): string
            {
                return $this->attributeName($attribute);
            }
        };
    }

    private function stubTaxonomy(string $slug, string $label, string $singularName): void
    {
        $taxonomy = Mockery::mock(WP_Taxonomy::class);
        $taxonomy->label = $label;
        $taxonomy->labels = (object) [
            'name' => $label,
            'singular_name' => $singularName,
        ];

        when('get_taxonomy')->alias(
            static fn (string $requested) => $requested === $slug ? $taxonomy : false
        );
    }

    /**
     * GIVEN a taxonomy attribute whose taxonomy label is "Product Size" and singular name "Size"
     * WHEN the attribute name is determined
     * THEN the merchant-entered singular name is returned
     */
    public function testTaxonomyAttributeUsesSingularName(): void
    {
        $this->stubTaxonomy('pa_size', 'Product Size', 'Size');
        $attribute = new WC_Product_Attribute(
            ['name' => 'pa_size', 'taxonomy' => 'pa_size', 'is_taxonomy' => true]
        );

        self::assertSame('Size', $this->sut->name($attribute));
    }

    /**
     * GIVEN a taxonomy attribute whose taxonomy label is translated and does not contain "Product"
     * WHEN the attribute name is determined
     * THEN the singular name is returned, independent of the site locale
     */
    public function testTaxonomyAttributeNameIsIndependentOfTranslatedLabel(): void
    {
        $this->stubTaxonomy('pa_taille', 'Taille du produit', 'Taille');
        $attribute = new WC_Product_Attribute(
            ['name' => 'pa_taille', 'taxonomy' => 'pa_taille', 'is_taxonomy' => true]
        );

        self::assertSame('Taille', $this->sut->name($attribute));
    }

    /**
     * GIVEN a custom (non-taxonomy) attribute
     * WHEN the attribute name is determined
     * THEN the attribute's own name is returned, without a leading "pa_"
     *
     * @dataProvider customAttributeNameProvider
     */
    public function testCustomAttributeUsesItsOwnName(string $name, string $expected): void
    {
        $attribute = new WC_Product_Attribute(['name' => $name, 'is_taxonomy' => false]);

        self::assertSame($expected, $this->sut->name($attribute));
    }

    public function customAttributeNameProvider(): array
    {
        return [
            'plain name' => ['Material', 'Material'],
            'pa_ prefix stripped' => ['pa_material', 'material'],
        ];
    }

    /**
     * GIVEN an attribute given as a string
     * WHEN the attribute name is determined
     * THEN a leading "pa_" is stripped and everything else is kept
     *
     * @dataProvider stringNameProvider
     */
    public function testStringNameHasTaxonomyPrefixStripped(string $name, string $expected): void
    {
        self::assertSame($expected, $this->sut->name($name));
    }

    public function stringNameProvider(): array
    {
        return [
            'prefixed slug' => ['pa_color', 'color'],
            'plain name' => ['Color', 'Color'],
        ];
    }
}
