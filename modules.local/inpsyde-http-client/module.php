<?php

declare(strict_types=1);

namespace Inpsyde\Http;

if (!defined('ABSPATH')) {
    exit;
}

return static function (): HttpClientModule {
    return new HttpClientModule();
};
