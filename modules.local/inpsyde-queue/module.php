<?php

declare(strict_types=1);

namespace Inpsyde\Queue;

if (!defined('ABSPATH')) {
    exit;
}

return static function (): QueueModule {
    return new QueueModule();
};
