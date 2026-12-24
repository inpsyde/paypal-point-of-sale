<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Inpsyde\WcEvents;

if (!defined('ABSPATH')) {
    exit;
}

return static function (): WcEventsModule {
    return new WcEventsModule();
};
