<?php

declare (strict_types=1);
namespace Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\Exception;

/**
 * Thrown when a remote ID is linked to more than one local ID. It extends
 * IdNotFoundException so that callers that only expect one local ID skip it.
 */
class AmbiguousIdException extends IdNotFoundException
{
}
