<?php

declare (strict_types=1);
// phpcs:disable WordPress.WP.I18n.TextDomainMismatch -- The domain differs from the WordPress.org slug on purpose, see the paypal-pos.load-wordpress-org-language-pack service.
namespace Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Onboarding\Settings\View;

use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Onboarding\Settings\ButtonAction;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Onboarding\Settings\ButtonKind;
class UnhandledErrorView implements OnboardingView
{
    use ButtonRendererTrait;
    public function renderHeader(): string
    {
        ob_start();
        ?>

        <h2>
            <?php 
        esc_html_e('Critical error', 'paypal-point-of-sale');
        ?>
        </h2>

        <?php 
        return (string) ob_get_clean();
    }
    public function renderContent(): string
    {
        ob_start();
        ?>

        <p>
            <?php 
        esc_html_e("A critical error occurred.\n                Please check the WooCommerce logs for more details\n                and press 'Start over' to restart installation.", 'paypal-point-of-sale');
        ?>
        </p>

        <?php 
        return (string) ob_get_clean();
    }
    public function renderProceedButton(): string
    {
        return $this->renderActionButton(
            ButtonAction::DELETE,
            __('Start over', 'paypal-point-of-sale'),
            // do not make it red because the user does not have any other choice
            ['kind' => ButtonKind::PRIMARY]
        );
    }
    public function renderBackButton(): string
    {
        return '';
    }
}
