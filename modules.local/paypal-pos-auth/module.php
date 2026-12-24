<?php

declare(strict_types=1);

namespace Syde\PayPal\PointOfSale\Auth;

if (!defined('ABSPATH')) {
    exit;
}

return static function (): AuthModule {
    return new AuthModule();
};
