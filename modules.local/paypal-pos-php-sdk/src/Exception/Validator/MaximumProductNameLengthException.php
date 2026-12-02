<?php

declare(strict_types=1);

namespace Syde\PayPal\PointOfSale\PhpSdk\Exception\Validator;

use Exception;
use Syde\PayPal\PointOfSale\PhpSdk\Exception\ValidationErrorCodes;
use Syde\PayPal\PointOfSale\PhpSdk\Exception\ValidatorException;

final class MaximumProductNameLengthException extends Exception implements ValidatorException
{
    public function __construct(int $nameLength, int $maxLength)
    {
        parent::__construct(
            "The product name has {$nameLength} characters, more than the maximum of {$maxLength}"
        );
    }

    public function errorCodes(): array
    {
        return [ValidationErrorCodes::TOO_LONG_PRODUCT_NAME];
    }
}
