<?php

declare(strict_types=1);

namespace Syde\PayPal\PointOfSale\Assets;

if (!defined('ABSPATH')) {
    exit;
}

return static function (): AssetsModule {
    return new AssetsModule();
};
