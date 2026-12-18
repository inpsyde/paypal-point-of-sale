<?php

declare(strict_types=1);

// phpcs:disable WordPress.WP.I18n.TextDomainMismatch -- The domain differs from the WordPress.org slug on purpose, see the paypal-pos.load-wordpress-org-language-pack service.

namespace Syde\PayPal\PointOfSale\Notices\Notice\Admin;

use Syde\PayPal\PointOfSale\Notices\Notice\NoticeInterface;
use Syde\PayPal\PointOfSale\Onboarding\OnboardingState;

class WebhookRegistrationFailedNotice implements NoticeInterface
{
    private bool $isWebhookRegistered;

    /**
     * @var callable(): bool
     */
    private $isRegistrationPending;

    /**
     * @param callable(): bool $isRegistrationPending
     */
    public function __construct(bool $isWebhookRegistered, callable $isRegistrationPending)
    {
        $this->isWebhookRegistered = $isWebhookRegistered;
        $this->isRegistrationPending = $isRegistrationPending;
    }

    public function accepts(string $currentState): bool
    {
        if ($currentState !== OnboardingState::ONBOARDING_COMPLETED) {
            return false;
        }

        if ($this->isWebhookRegistered) {
            return false;
        }

        // A queued registration may still succeed, so show this notice only after it has run.
        return !($this->isRegistrationPending)();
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
