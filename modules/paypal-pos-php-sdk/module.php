<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk;

if (!defined('ABSPATH')) {
    exit;
}

return static function (): PhpSdkModule {
    return new PhpSdkModule();
};
