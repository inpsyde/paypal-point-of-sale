<?php

declare(strict_types=1);

// phpcs:disable Squiz.Functions.MultiLineFunctionDeclaration.SpaceAfterFunction

namespace Syde\Vendor\Zettle\Syde\PayPal\PointOfSale;

use Syde\Vendor\Zettle\Inpsyde\Assets\Asset;
use Syde\Vendor\Zettle\Inpsyde\Assets\AssetManager;
use Syde\Vendor\Zettle\Inpsyde\Modularity\Module\ExecutableModule;
use Syde\Vendor\Zettle\Inpsyde\Modularity\Module\ExtendingModule;
use Syde\Vendor\Zettle\Inpsyde\Modularity\Module\ModuleClassNameIdTrait;
use Syde\Vendor\Zettle\Inpsyde\Modularity\Module\ServiceModule;
use Syde\Vendor\Zettle\MetaboxOrchestra\Bootstrap;
use Syde\Vendor\Zettle\MetaboxOrchestra\Boxes;
use Syde\Vendor\Zettle\MetaboxOrchestra\Metabox;
use Syde\Vendor\Zettle\Psr\Container\ContainerInterface as C;

class PluginModule implements ServiceModule, ExtendingModule, ExecutableModule
{
    use ModuleClassNameIdTrait;

    public function services(): array
    {
        return require __DIR__ . '/services.php';
    }

    public function extensions(): array
    {
        return require __DIR__ . '/extensions.php';
    }

    public function run(C $container): bool
    {
        add_action(
            'init',
            function () use ($container) {
                $this->registerAssets($container);
                $this->registerMetaboxOrchestration($container);

                /**
                 * Fire an action when the plugin is fully set up and ready to go.
                 * This includes a completed onboarding and working API authentication
                 */
                if ($container->get('paypal-pos.init-possible')) {
                    do_action('paypal-point-of-sale.init'); // Do we want to pass the container here maybe?
                }
            },
            PHP_INT_MAX
        );

        $loadLanguagePack = $container->get('paypal-pos.load-wordpress-org-language-pack');
        add_action('init', $loadLanguagePack, 0);
        add_action('change_locale', $loadLanguagePack);

        add_action('paypal-point-of-sale.migrate', $container->get('paypal-pos.clear-cache'));

        return true;
    }

    /**
     * @param C $container
     *
     * phpcs:disable Generic.Metrics.NestingLevel.TooHigh
     */
    public function registerAssets(C $container): void
    {
        add_action(
            AssetManager::ACTION_SETUP,
            static function (AssetManager $assetManager) use ($container): void {
                $assets = $container->get('inpsyde.assets.registry');

                if (empty($assets)) {
                    return;
                }

                foreach ($assets as $asset) {
                    if (!($asset instanceof Asset)) {
                        continue;
                    }

                    $assetManager->register($asset);
                }
            }
        );
    }

    /**
     * @param C $container
     *
     * phpcs:disable Generic.Metrics.NestingLevel.TooHigh
     */
    public function registerMetaboxOrchestration(C $container): void
    {
        Bootstrap::bootstrap();

        add_action(
            Boxes::REGISTER_BOXES,
            static function (Boxes $boxes) use ($container): void {
                $metaboxes = $container->get('inpsyde.metabox.registry');

                foreach ($metaboxes as $metabox) {
                    if (!$metabox instanceof Metabox) {
                        continue;
                    }

                    $boxes->add_box($metabox);
                }
            }
        );
    }
}
