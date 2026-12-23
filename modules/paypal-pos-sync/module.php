<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Sync;

if (!defined('ABSPATH')) {
    exit;
}

return static function (): SyncModule {
    return new SyncModule();
};
