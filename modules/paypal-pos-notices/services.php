<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Notices;

use Syde\Vendor\Zettle\Psr\Container\ContainerInterface as C;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Notices\Notice\Admin\CompleteOnboardingNotice;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Notices\Notice\Admin\GlobalConnectionFailedNotice;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Notices\Notice\Admin\IntegrationConnectionFailedNotice;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Notices\Notice\Admin\SharedLinksRepairedNotice;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Notices\Notice\Admin\WebhookRegisteredElsewhereNotice;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Notices\Notice\Admin\WebhookRegistrationFailedNotice;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Notices\Notice\NoticeDelegator;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Notices\Notice\NoticeInterface;
use WP_Screen;

if (!defined('ABSPATH')) {
    exit;
}

return [
    'paypal-pos.notices.is-plugins-page' => static function (C $container): callable {
        return static function (): bool {
            $screen = function_exists('get_current_screen') ? get_current_screen() : null;
            return $screen instanceof WP_Screen && $screen->id === 'plugins';
        };
    },
    'paypal-pos.notices.notification.notice.info.complete-onboarding' => static function (
        C $container
    ): NoticeInterface {
        return new CompleteOnboardingNotice(
            $container->get('paypal-pos.notices.is-plugins-page'),
            $container->get('paypal-pos.settings.url')
        );
    },
    'paypal-pos.notices.notification.notice.error.global.auth-failed' => static function (
        C $container
    ): NoticeInterface {
        return new GlobalConnectionFailedNotice(
            $container->get('paypal-pos.settings.is-integration-page'),
            $container->get('paypal-pos.auth.is-failed'),
            $container->get('paypal-pos.settings.url')
        );
    },
    'paypal-pos.notices.notification.notice.error.integration.auth-failed' => static function (
        C $container
    ): NoticeInterface {
        return new IntegrationConnectionFailedNotice(
            $container->get('paypal-pos.settings.is-integration-page'),
            $container->get('paypal-pos.onboarding.api-auth-check'),
            $container->get('paypal-pos.settings.is-settings-save-request'),
            $container->get('paypal-pos.settings.account.link.api-key-creation-url')
        );
    },
    'paypal-pos.notices.notification.notice.error.webhook-registration-failed' => static function (
        C $container
    ): NoticeInterface {
        return new WebhookRegistrationFailedNotice(
            $container->get('paypal-pos.webhook.signing-key') !== '',
            $container->get('paypal-pos.webhook.is-registration-pending')
        );
    },
    'paypal-pos.notices.notification.notice.error.webhook-registered-elsewhere' => static function (
        C $container
    ): NoticeInterface {
        return new WebhookRegisteredElsewhereNotice(
            $container->get('paypal-pos.webhook.registered-elsewhere'),
            $container->get('paypal-pos.webhook.is-registration-pending'),
            $container->get('paypal-pos.webhook.listener.url')
        );
    },
    'paypal-pos.notices.shared-link-repairs.acknowledged-count' => static function (C $container): int {
        $setupInfo = $container->get('paypal-pos.setup-info');

        return $setupInfo->has(SharedLinksRepairedNotice::ACKNOWLEDGED_KEY)
            ? (int) $setupInfo->get(SharedLinksRepairedNotice::ACKNOWLEDGED_KEY)
            : 0;
    },
    'paypal-pos.notices.notification.notice.warning.shared-links-repaired' => static function (
        C $container
    ): NoticeInterface {
        return new SharedLinksRepairedNotice(
            $container->get('paypal-pos.sync.shared-link-repairs'),
            $container->get('paypal-pos.notices.shared-link-repairs.acknowledged-count'),
            current_user_can('manage_woocommerce'),
            admin_url('admin.php?page=wc-status'),
            wp_nonce_url(
                add_query_arg(SharedLinksRepairedNotice::DISMISS_ARG, '1'),
                SharedLinksRepairedNotice::DISMISS_ACTION
            )
        );
    },
    'paypal-pos.notices.dismiss-shared-links-repaired' => static function (C $container): callable {
        // Runs on admin_init, so the notice rendered later in the same request is already gone.
        return static function () use ($container): void {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            if (!isset($_GET[SharedLinksRepairedNotice::DISMISS_ARG]) || !current_user_can('manage_woocommerce')) {
                return;
            }
            check_admin_referer(SharedLinksRepairedNotice::DISMISS_ACTION);

            $container->get('paypal-pos.setup-info')->set(
                SharedLinksRepairedNotice::ACKNOWLEDGED_KEY,
                count($container->get('paypal-pos.sync.shared-link-repairs'))
            );
        };
    },
    'paypal-pos.notices.notification.notices' => static function (C $container): array {
        return [
            $container->get('paypal-pos.notices.notification.notice.info.complete-onboarding'),
            $container->get('paypal-pos.notices.notification.notice.error.global.auth-failed'),
            $container->get('paypal-pos.notices.notification.notice.error.integration.auth-failed'),
            $container->get('paypal-pos.notices.notification.notice.error.webhook-registration-failed'),
            $container->get('paypal-pos.notices.notification.notice.error.webhook-registered-elsewhere'),
            $container->get('paypal-pos.notices.notification.notice.warning.shared-links-repaired'),
        ];
    },
    'paypal-pos.notices.notification.delegator' => static function (C $container): NoticeDelegator {
        return new NoticeDelegator(
            ...$container->get('paypal-pos.notices.notification.notices')
        );
    },
];
