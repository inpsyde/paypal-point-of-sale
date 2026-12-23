<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Settings;

if (!defined('ABSPATH')) {
    exit;
}

return static function (): SettingsModule {
    return new SettingsModule();
};
