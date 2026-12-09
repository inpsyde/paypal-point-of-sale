<?php

declare(strict_types=1);

namespace Syde\PayPal\PointOfSale\FeatureFlags;

/**
 * Demo only: a mock campaign banner in wp-admin, shown while the demo-campaign-banner flag is on.
 */
final class DemoCampaignBanner
{
    public const FLAG = 'demo-campaign-banner';

    private const STYLES = <<<'CSS'
    .paypal-pos-demo-campaign {
        display: flex;
        align-items: center;
        gap: 24px;
        padding: 20px 24px;
        border: 0;
        border-radius: 8px;
        background: linear-gradient(110deg, #001c64 0%, #003087 55%, #0070e0 100%);
        color: #fff;
        box-shadow: 0 4px 14px rgba(0, 28, 100, 0.25);
    }
    .paypal-pos-demo-campaign__icon {
        flex: none;
        font-size: 40px;
        line-height: 1;
    }
    .paypal-pos-demo-campaign__body { flex: 1; }
    .paypal-pos-demo-campaign__tag {
        display: inline-block;
        margin-bottom: 6px;
        padding: 2px 8px;
        border-radius: 999px;
        background: #ffd140;
        color: #001c64;
        font-size: 11px;
        font-weight: 600;
        letter-spacing: 0.04em;
        text-transform: uppercase;
    }
    .paypal-pos-demo-campaign h2 {
        margin: 0 0 4px;
        color: #fff;
        font-size: 18px;
    }
    .paypal-pos-demo-campaign p {
        margin: 0;
        padding: 0;
        color: #dbe7ff;
        font-size: 14px;
    }
    .paypal-pos-demo-campaign .button {
        flex: none;
        border-color: #fff;
        background: #fff;
        color: #003087;
        font-weight: 600;
    }
    CSS;

    public function __construct(private readonly Flags $flags, private readonly string $settingsUrl)
    {
    }

    public function render(): void
    {
        if (!current_user_can('manage_woocommerce') || !$this->flags->isOn(self::FLAG)) {
            return;
        }

        ?>
        <div class="notice paypal-pos-demo-campaign">
            <style><?php echo self::STYLES; // phpcs:ignore WordPress.Security.EscapeOutput ?></style>
            <div class="paypal-pos-demo-campaign__icon" aria-hidden="true">🎁</div>
            <div class="paypal-pos-demo-campaign__body">
                <span class="paypal-pos-demo-campaign__tag">Demo campaign</span>
                <h2>Holiday season with PayPal Point of Sale</h2>
                <p>Take card payments at your pop-up stores with Tap to Pay on your phone. Your in-store sales show up in WooCommerce automatically.</p>
            </div>
            <a class="button button-hero" href="<?php echo esc_url($this->settingsUrl); ?>">
                Get started
            </a>
        </div>
        <?php
    }
}
