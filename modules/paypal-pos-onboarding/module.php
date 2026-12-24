<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Onboarding;

if (!defined('ABSPATH')) {
    exit;
}

return static function (): OnboardingModule {
    return new OnboardingModule();
};
