<?php

declare(strict_types=1);

namespace Syde\PayPal\PointOfSale\PhpSdk\Exception\Validator;

use Exception;
use Syde\PayPal\PointOfSale\PhpSdk\Exception\ValidationErrorCodes;
use Syde\PayPal\PointOfSale\PhpSdk\Exception\ValidatorException;

final class MinimumProductNameLengthException extends Exception implements ValidatorException
{
    public function __construct(int $minLength)
    {
        parent::__construct(
            "The product name is shorter than the minimum of {$minLength} characters"
        );
    }

    public function errorCodes(): array
    {
        return [ValidationErrorCodes::TOO_SHORT_PRODUCT_NAME];
    }
}
