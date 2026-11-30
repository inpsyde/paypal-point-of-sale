<?php

declare(strict_types=1);

namespace Syde\PayPal\PointOfSale\OrderSync\Backfill;

use Syde\PayPal\PointOfSale\Container\WritableContainerInterface;
use Syde\PayPal\PointOfSale\Notices\Notice\NoticeInterface;

/**
 * Points merchants who onboarded with the order-sync flag off to the historical import.
 */
class PastSalesNotice implements NoticeInterface
{
    // Set by PosOrdersModule, which also loads with the order-sync flag off.
    public const PENDING_KEY = 'order_sync_past_sales_notice';
    // WooCommerce fires woocommerce_hide_{name}_notice on dismiss.
    public const WOOCOMMERCE_NOTICE_NAME = 'paypal_pos_past_sales';

    private WritableContainerInterface $setupInfo;

    private bool $orderCreationEnabled;

    public function __construct(WritableContainerInterface $setupInfo, bool $orderCreationEnabled)
    {
        $this->setupInfo = $setupInfo;
        $this->orderCreationEnabled = $orderCreationEnabled;
    }

    public function isPending(): bool
    {
        return $this->setupInfo->has(self::PENDING_KEY);
    }

    public function dismiss(): void
    {
        if ($this->isPending()) {
            $this->setupInfo->unset(self::PENDING_KEY);
        }
    }

    public function accepts(string $currentState): bool
    {
        // Stays pending while order creation is off, so it shows once the merchant turns it on.
        if (!$this->orderCreationEnabled || !$this->isPending()) {
            return false;
        }

        return current_user_can('manage_woocommerce') && $this->isShownOnCurrentScreen();
    }

    public function render(): string
    {
        $toolsUrl = admin_url('admin.php?page=wc-status&tab=tools');
        // WooCommerce doesn't redirect on dismiss: a kept action and _wpnonce would rerun that action.
        $dismissUrl = wp_nonce_url(
            add_query_arg(
                'wc-hide-notice',
                self::WOOCOMMERCE_NOTICE_NAME,
                remove_query_arg(['action', '_wpnonce'])
            ),
            'woocommerce_hide_notices_nonce',
            '_wc_notice_nonce'
        );
        ob_start();
        ?>
        <div class="notice notice-info">
            <p>
                <?php esc_html_e(
                    'PayPal Point of Sale now creates WooCommerce orders from your new POS sales. To import your past sales too, use "Import historical orders" in WooCommerce > Status > Tools.',
                    'paypal-point-of-sale'
                ); ?>
            </p>
            <p>
                <a class="button button-primary" href="<?php echo esc_url($toolsUrl); ?>">
                    <?php esc_html_e('Go to Tools', 'paypal-point-of-sale'); ?>
                </a>
                <a class="button button-secondary" href="<?php echo esc_url($dismissUrl); ?>">
                    <?php esc_html_e('Dismiss', 'paypal-point-of-sale'); ?>
                </a>
            </p>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    // WooCommerce's notice screens, plus the dashboard and Plugins.
    private function isShownOnCurrentScreen(): bool
    {
        $screen = get_current_screen();
        if (!$screen || !function_exists('wc_get_screen_ids')) {
            return false;
        }

        return in_array($screen->id, [...wc_get_screen_ids(), 'dashboard', 'plugins'], true);
    }
}
