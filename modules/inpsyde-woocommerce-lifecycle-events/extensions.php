<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Inpsyde\WcEvents;

use Syde\Vendor\Zettle\Inpsyde\WcEvents\Event\ProductEventListenerRegistry;
use Syde\Vendor\Zettle\Psr\Container\ContainerInterface;
use WC_Product;
use WC_Product_Simple;
use WC_Product_Variable;

if (!defined('ABSPATH')) {
    exit;
}

return [
    'inpsyde.wc-lifecycle-events.products.listener-provider' => static function (
        ProductEventListenerRegistry $provider,
        ContainerInterface $container
    ): ProductEventListenerRegistry {
        /**
         * The following hooks are temporarily left here for testing and
         * debugging purposes. They should be removed later.
         */
        $provider->onChange(
            static function (WC_Product $new, WC_Product $old): void {
                $success = 'Some product has changed!';
            },
            // @phpstan-ignore argument.type
            static function (WC_Product_Simple $new, WC_Product_Simple $old): void {
                $success = 'A simple product has changed!';
            },
            // @phpstan-ignore argument.type
            static function (WC_Product_Variable $new, WC_Product_Variable $old): void {
                $oldChildren = $old->get_children();
                $newChildren = $new->get_children();
                $success = 'A variable product has changed!';
            }
        );
        $provider->onPublish(
            static function (WC_Product $new, WC_Product $old): void {
                $success = 'A product was published!';
            }
        );

        $provider->onTrash(
            static function (WC_Product $new, WC_Product $old): void {
                $success = 'A product was moved to trash';
            }
        );

        $provider->onDraft(
            static function (WC_Product $new, WC_Product $old): void {
                $success = 'A product was moved to draft';
            }
        );

        $provider->onDelete(
            static function (WC_Product $new, WC_Product $old): void {
                $success = 'A product was deleted';
            }
        );
        $provider->onPropertyChange(
            'description',
            static function (WC_Product $new, WC_Product $old): void {
                $oldDesc = $old->get_description();
                $newDesc = $new->get_description();
                $success = 'Description changed!';
            }
        );
        $provider->onPropertyChange(
            'stock_quantity',
            static function (WC_Product $new, WC_Product $old): void {
                $oldStock = $old->get_stock_quantity();
                $newStock = $new->get_stock_quantity();
                $success = 'Stock changed!';
            }
        );

        $provider->onTypeChange(
            static function (WC_Product $new): void {
                $success = 'Type changed!';
            }
        );

        return $provider;
    },

];
