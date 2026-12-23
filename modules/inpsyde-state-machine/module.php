<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Inpsyde\StateMachine;

if (!defined('ABSPATH')) {
    exit;
}

return static function (): StateMachineModule {
    return new StateMachineModule();
};
