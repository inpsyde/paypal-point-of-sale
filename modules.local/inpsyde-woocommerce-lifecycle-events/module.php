<?php

declare(strict_types=1);

namespace Inpsyde\WcEvents;

if (!defined('ABSPATH')) {
    exit;
}

return static function (): WcEventsModule {
    return new WcEventsModule();
};
