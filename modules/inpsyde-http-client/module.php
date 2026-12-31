<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Inpsyde\Http;

if (!defined('ABSPATH')) {
    exit;
}

return static function (): HttpClientModule {
    return new HttpClientModule();
};
