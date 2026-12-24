<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Notices;

if (!defined('ABSPATH')) {
    exit;
}

return static function (): NoticesModule {
    return new NoticesModule();
};
