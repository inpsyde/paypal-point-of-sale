<?php

declare(strict_types=1);

namespace Syde\PayPal\PointOfSale\Notices\Notice\Admin;

use Syde\PayPal\PointOfSale\Notices\Notice\NoticeInterface;
use Syde\PayPal\PointOfSale\Onboarding\OnboardingState;

class WebhookRegistrationFailedNotice implements NoticeInterface
{
    private bool $isWebhookRegistered;

    public function __construct(bool $isWebhookRegistered)
    {
        $this->isWebhookRegistered = $isWebhookRegistered;
    }

    public function accepts(string $currentState): bool
    {
        if ($currentState !== OnboardingState::ONBOARDING_COMPLETED) {
            return false;
        }

        return !$this->isWebhookRegistered;
    }

    public function render(): string
    {
        ob_start() ?>

        <div class="notice notice-error zettle" style="padding: 1.2rem 1rem">
            <h4 style="margin-top: 0; margin-bottom: .5rem;">
                <?php esc_html_e(
                    'PayPal Point of Sale - Webhook registration failed',
                    'paypal-point-of-sale'
                ); ?>
            </h4>

            <p>
                <?php esc_html_e(
                    'Stock changes made in PayPal Point of Sale do not reach WooCommerce because the plugin could not register its webhooks. Check the WooCommerce logs for the cause, then deactivate and reactivate the plugin to try again.',
                    'paypal-point-of-sale'
                ); ?>
            </p>
        </div>

        <?php return (string) ob_get_clean();
    }
}
