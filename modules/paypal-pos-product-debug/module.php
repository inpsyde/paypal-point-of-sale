<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\ProductDebug;

if (!defined('ABSPATH')) {
    exit;
}

return static function (): ProductDebugModule {
    return new ProductDebugModule();
};
