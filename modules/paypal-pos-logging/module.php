<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Logging;

if (!defined('ABSPATH')) {
    exit;
}

return static function (): ZettleLoggingModule {
    return new ZettleLoggingModule();
};
