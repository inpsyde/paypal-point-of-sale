<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Inpsyde\Queue;

if (!defined('ABSPATH')) {
    exit;
}

return static function (): QueueModule {
    return new QueueModule();
};
