<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Queue;

if (!defined('ABSPATH')) {
    exit;
}

return static function (): ZettleQueueModule {
    return new ZettleQueueModule();
};
