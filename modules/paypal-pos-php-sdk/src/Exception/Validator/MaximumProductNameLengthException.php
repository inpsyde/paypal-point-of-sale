<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\Exception\Validator;

use Exception;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\Exception\ValidationErrorCodes;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\Exception\ValidatorException;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\Validator\ProductValidator;

final class MaximumProductNameLengthException extends Exception implements ValidatorException
{
    public function __construct(int $characterCount, int $nameUtf16Length)
    {
        $maxLength = ProductValidator::MAXIMUM_NAME_LENGTH;

        if ($nameUtf16Length === $characterCount) {
            parent::__construct(
                "The product name is {$characterCount} characters long. "
                . "The maximum is {$maxLength} characters."
            );

            return;
        }

        parent::__construct(
            "The product name is {$nameUtf16Length} UTF-16 code units long. "
            . "The maximum is {$maxLength} UTF-16 code units. "
            . "Emoji and some other characters count as more than one unit."
        );
    }

    public function errorCodes(): array
    {
        return [ValidationErrorCodes::TOO_LONG_PRODUCT_NAME];
    }
}
