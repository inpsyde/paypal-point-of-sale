<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\ProductSettings;

if (!defined('ABSPATH')) {
    exit;
}

return static function (): ProductSettingsModule {
    return new ProductSettingsModule();
};
