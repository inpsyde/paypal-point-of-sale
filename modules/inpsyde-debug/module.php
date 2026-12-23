<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Inpsyde\Debug;

if (!defined('ABSPATH')) {
    exit;
}

return static function (): InpsydeDebugModule {
    return new InpsydeDebugModule();
};
