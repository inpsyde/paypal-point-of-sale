<?php

declare(strict_types=1);

// phpcs:disable WordPress.WP.I18n.TextDomainMismatch -- The domain differs from the WordPress.org slug on purpose, see the paypal-pos.load-wordpress-org-language-pack service.

namespace Syde\PayPal\PointOfSale\Notices\Notice\Admin;

use Syde\PayPal\PointOfSale\Notices\Notice\NoticeInterface;
use Syde\PayPal\PointOfSale\Onboarding\OnboardingState;

class WebhookRegisteredElsewhereNotice implements NoticeInterface
{
    private bool $isRegisteredElsewhere;

    /**
     * @var callable(): bool
     */
    private $isRegistrationPending;

    private string $siteWebhookUrl;

    /**
     * @param callable(): bool $isRegistrationPending
     */
    public function __construct(
        bool $isRegisteredElsewhere,
        callable $isRegistrationPending,
        string $siteWebhookUrl
    ) {

        $this->isRegisteredElsewhere = $isRegisteredElsewhere;
        $this->isRegistrationPending = $isRegistrationPending;
        $this->siteWebhookUrl = $siteWebhookUrl;
    }

    public function accepts(string $currentState): bool
    {
        if ($currentState !== OnboardingState::ONBOARDING_COMPLETED) {
            return false;
        }

        if (!$this->isRegisteredElsewhere) {
            return false;
        }

        // A queued registration may still subscribe this site's webhook URL, so do not show the notice
        // until it has run.
        return !($this->isRegistrationPending)();
    }

    public function render(): string
    {
        ob_start() ?>

        <div class="notice notice-error zettle" style="padding: 1.2rem 1rem">
            <h4 style="margin-top: 0; margin-bottom: .5rem;">
                <?php esc_html_e(
                    'PayPal Point of Sale - Webhook address changed',
                    'paypal-point-of-sale'
                ); ?>
            </h4>

            <p>
                <?php echo esc_html(
                    sprintf(
                        /* translators: %s: This site's webhook URL, the address that PayPal Point of Sale should send stock changes to. */
                        __(
                            'PayPal Point of Sale sends stock changes to an address other than this site\'s (%s). This happens after the site was copied, its domain or home URL changed, or its permalink settings changed. To receive stock changes here, deactivate and reactivate the plugin. If this site is a copy, the original site keeps its webhooks.',
                            'paypal-point-of-sale'
                        ),
                        $this->siteWebhookUrl
                    )
                ); ?>
            </p>
        </div>

        <?php return (string) ob_get_clean();
    }
}
