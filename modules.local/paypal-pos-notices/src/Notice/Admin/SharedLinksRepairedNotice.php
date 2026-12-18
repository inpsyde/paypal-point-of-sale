<?php

declare(strict_types=1);

// phpcs:disable WordPress.WP.I18n.TextDomainMismatch -- The domain differs from the WordPress.org slug on purpose, see the paypal-pos.load-wordpress-org-language-pack service.

namespace Syde\PayPal\PointOfSale\Notices\Notice\Admin;

use Syde\PayPal\PointOfSale\Notices\Notice\NoticeInterface;
use Syde\PayPal\PointOfSale\Onboarding\OnboardingState;

/**
 * Asks the merchant to recount the stock of the products that the shared-link repair relinked.
 * It shows the repairs recorded after the last dismissal, so a later repair shows it again.
 */
class SharedLinksRepairedNotice implements NoticeInterface
{
    public const ACKNOWLEDGED_KEY = 'shared_link_repairs_acknowledged';

    public const DISMISS_ARG = 'paypal-pos-dismiss-shared-links-repaired';

    public const DISMISS_ACTION = 'paypal-pos-dismiss-shared-links-repaired';

    /**
     * @var array<array{kept: int, relinked: int[]}>
     */
    private array $repairs;

    private int $dismissedRepairCount;

    private bool $canManage;

    private string $statusReportUrl;

    private string $dismissUrl;

    /**
     * @param array<array{kept: int, relinked: int[]}> $repairs
     */
    public function __construct(
        array $repairs,
        int $dismissedRepairCount,
        bool $canManage,
        string $statusReportUrl,
        string $dismissUrl
    ) {

        $this->repairs = $repairs;
        $this->dismissedRepairCount = $dismissedRepairCount;
        $this->canManage = $canManage;
        $this->statusReportUrl = $statusReportUrl;
        $this->dismissUrl = $dismissUrl;
    }

    public function accepts(string $currentState): bool
    {
        if ($currentState !== OnboardingState::ONBOARDING_COMPLETED || !$this->canManage) {
            return false;
        }

        return $this->pendingRelinkedCount() > 0;
    }

    public function render(): string
    {
        $count = $this->pendingRelinkedCount();

        ob_start() ?>

        <div class="notice notice-warning zettle" style="padding: 1.2rem 1rem">
            <h4 style="margin-top: 0; margin-bottom: .5rem;">
                <?php esc_html_e('PayPal Point of Sale - Products relinked', 'paypal-point-of-sale'); ?>
            </h4>

            <p style="padding-bottom: .5rem;">
                <?php echo esc_html(
                    sprintf(
                        /* translators: %d is the number of products that were given their own PayPal Point of Sale product during the update because they shared one with another product. Products that kept the shared product are not counted. */
                        __(
                            'Several WooCommerce products were synced to the same PayPal Point of Sale product, so a stock change to one also changed the others. %d product(s) now have their own PayPal Point of Sale product. Recount the stock of all affected products in WooCommerce and PayPal Point of Sale, including the products that kept the original one.',
                            'paypal-point-of-sale'
                        ),
                        $count
                    )
                ); ?>
            </p>

            <a class="button button-primary" href="<?php echo esc_url($this->statusReportUrl); ?>">
                <?php esc_html_e('View affected products', 'paypal-point-of-sale'); ?>
            </a>
            <a class="button button-secondary" href="<?php echo esc_url($this->dismissUrl); ?>">
                <?php esc_html_e('Dismiss', 'paypal-point-of-sale'); ?>
            </a>
        </div>

        <?php return (string) ob_get_clean();
    }

    private function pendingRelinkedCount(): int
    {
        $count = 0;
        foreach (array_slice($this->repairs, $this->dismissedRepairCount) as $repair) {
            $count += count($repair['relinked']);
        }

        return $count;
    }
}
