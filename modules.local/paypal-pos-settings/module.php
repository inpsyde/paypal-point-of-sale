<?php

declare(strict_types=1);

namespace Syde\PayPal\PointOfSale\Settings;

if (!defined('ABSPATH')) {
    exit;
}

return static function (): SettingsModule {
    return new SettingsModule();
};
