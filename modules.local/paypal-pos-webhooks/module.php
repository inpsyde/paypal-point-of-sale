<?php

declare(strict_types=1);

namespace Syde\PayPal\PointOfSale\Webhooks;

if (!defined('ABSPATH')) {
    exit;
}

return static function (): WebhookModule {
    return new WebhookModule();
};
