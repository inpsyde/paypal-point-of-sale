<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\Validator;

use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\DAL\Entity\Product\ProductInterface;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\Exception\Validator\MaximumProductNameLengthException;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\Exception\Validator\MaximumVariantsException;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\Exception\Validator\MinimumProductNameLengthException;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\Exception\Validator\MinimumVariantsException;

// phpcs:disable SlevomatCodingStandard.TypeHints.PropertyTypeHint.MissingAnyTypeHint
class ProductValidator implements ValidatorInterface
{
    public const MINIMUM_VARIANTS_AMOUNT = 0;
    public const MAXIMUM_VARIANTS_AMOUNT = 99;
    public const MINIMUM_NAME_LENGTH = 1;
    public const MAXIMUM_NAME_LENGTH = 256;

    public function accepts(mixed $entity): bool
    {
        return $entity instanceof ProductInterface;
    }

    /**
     * @throws MinimumProductNameLengthException
     *
     * @throws MaximumProductNameLengthException
     *
     * @throws MaximumVariantsException
     *
     * @throws MinimumVariantsException
     */
    public function validate(mixed $product): bool
    {
        assert($product instanceof ProductInterface);

        $this->validateNameLength($product);
        $this->validateMinimumVariants($product);
        $this->validateMaximumVariants($product);

        return true;
    }

    /**
     * @throws MinimumProductNameLengthException
     *
     * @throws MaximumProductNameLengthException
     */
    private function validateNameLength(ProductInterface $product): void
    {
        $name = $product->name();
        // PayPal POS counts UTF-16 code units: each code point outside the Basic Multilingual Plane counts as 2 (e.g. emoji).
        $nameUtf16Length = intdiv(strlen(mb_convert_encoding($name, 'UTF-16LE', 'UTF-8')), 2);

        if ($nameUtf16Length < self::MINIMUM_NAME_LENGTH) {
            throw new MinimumProductNameLengthException();
        }

        if ($nameUtf16Length > self::MAXIMUM_NAME_LENGTH) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
            throw new MaximumProductNameLengthException(mb_strlen($name), $nameUtf16Length);
        }
    }

    /**
     * @param ProductInterface $product
     *
     * @return bool
     *
     * @throws MinimumVariantsException
     *
     */
    public function validateMinimumVariants(ProductInterface $product): bool
    {
        if (count($product->variants()->all()) === self::MINIMUM_VARIANTS_AMOUNT) {
            throw new MinimumVariantsException(esc_html($product->name()));
        }

        return true;
    }

    /**
     * @param ProductInterface $product
     *
     * @return bool
     *
     * @throws MaximumVariantsException
     *
     */
    public function validateMaximumVariants(ProductInterface $product): bool
    {
        $variantsAmount = count($product->variants()->all());

        if ($variantsAmount > self::MAXIMUM_VARIANTS_AMOUNT) {
            throw new MaximumVariantsException(esc_html($product->name()), (int) $variantsAmount);
        }

        return true;
    }
}
