<?php

declare(strict_types=1);

namespace Inpsyde\StateMachine;

if (!defined('ABSPATH')) {
    exit;
}

return static function (): StateMachineModule {
    return new StateMachineModule();
};
