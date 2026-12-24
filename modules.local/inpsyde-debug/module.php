<?php

declare(strict_types=1);

namespace Inpsyde\Debug;

if (!defined('ABSPATH')) {
    exit;
}

return static function (): InpsydeDebugModule {
    return new InpsydeDebugModule();
};
