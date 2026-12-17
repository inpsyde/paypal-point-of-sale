<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Sync;

use Exception;
use Syde\Vendor\Zettle\Inpsyde\Modularity\Module\ExecutableModule;
use Syde\Vendor\Zettle\Inpsyde\Modularity\Module\ExtendingModule;
use Syde\Vendor\Zettle\Inpsyde\Modularity\Module\ModuleClassNameIdTrait;
use Syde\Vendor\Zettle\Inpsyde\Modularity\Module\ServiceModule;
use Syde\Vendor\Zettle\Psr\Container\ContainerInterface;
use WP_CLI;

class SyncModule implements ServiceModule, ExtendingModule, ExecutableModule
{
    use ModuleClassNameIdTrait;

    public function services(): array
    {
        return require __DIR__ . '/../services.php';
    }

    public function extensions(): array
    {
        return require __DIR__ . '/../extensions.php';
    }

    public function run(ContainerInterface $container): bool
    {
        add_action(
            'cli_init',
            static function () use ($container): void {
                try {
                    WP_CLI::add_command(
                        "zettle sync",
                        $container->get('paypal-pos.sync.cli.sync-product')
                    );
                    WP_CLI::add_command(
                        "zettle unlink",
                        $container->get('paypal-pos.sync.cli.unlink-product')
                    );
                    WP_CLI::add_command(
                        "zettle reset",
                        $container->get('paypal-pos.sync.cli.reset')
                    );
                    WP_CLI::add_command(
                        "zettle export",
                        $container->get('paypal-pos.sync.cli.export')
                    );
                    WP_CLI::add_command(
                        'zettle exclude',
                        $container->get('paypal-pos.sync.cli.exclude')
                    );
                } catch (Exception $exception) {
                }
            }
        );

        add_action('paypal-point-of-sale.migrate', $container->get('paypal-pos.sync.repair-shared-links'));

        $logger = $container->get('paypal-pos.logger');

        // without is_admin it triggers multiple time in ajax requests
        // also to avoid performance issues for users
        if (
            is_admin()
            && $container->get('paypal-pos.sync.price-sync-enabled')
            && !$container->get('paypal-pos.auth.is-failed')
        ) {
            try {
                $settings = $container->get('paypal-pos.settings');

                $storeComparison = $container->get('paypal-pos.onboarding.comparison.store');
                if (!$storeComparison->canSyncPrices()) {
                    $logger->info('Cannot sync prices with PayPal Point of Sale anymore, check your WC settings (currency, country, taxes).');

                    $settings->set('sync_price_strategy', PriceSyncMode::DISABLED);
                }
            } catch (Exception $exception) {
                // likely happens on auth failure when refreshing account data
                $logger->debug('Settings check failed. ' . $exception->getMessage());
            }
        }

        return true;
    }
}
