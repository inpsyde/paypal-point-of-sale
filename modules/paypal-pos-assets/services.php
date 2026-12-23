<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Assets;

use Syde\Vendor\Zettle\Psr\Container\ContainerInterface as C;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Onboarding\SyncCollisionStrategy;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Sync\Job\EnqueueProductSyncJob;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Sync\Job\ExportProductJob;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Sync\Job\WipeRemoteProductsJob;

if (!defined('ABSPATH')) {
    exit;
}

return [
    'paypal-pos.assets.url' => static function (C $container): string {
        return plugin_dir_url(__FILE__) . 'assets';
    },
    'paypal-pos.assets.img-resources-url' => static function (C $container): string {
        return plugin_dir_url(__FILE__) . 'resources/img';
    },
    'paypal-pos.assets.sync-job-types' => static function (C $container): array {
        $jobTypes = [
            'prepare' => [
                EnqueueProductSyncJob::TYPE,
            ],
            'sync' => [
                ExportProductJob::TYPE,
            ],
        ];
        $settings = $container->get('paypal-pos.settings');

        if ($settings->has('sync_collision_strategy')) {
            $collisionStrategy = $settings->get('sync_collision_strategy');

            if ($collisionStrategy === SyncCollisionStrategy::WIPE) {
                $jobTypes['prepare'][] = WipeRemoteProductsJob::TYPE;
            }
        }

        return $jobTypes;
    },
    'paypal-pos.assets.should-enqueue.all' => static function (C $container): callable {
        return static function (): bool {
            return true;
        };
    },
    'paypal-pos.assets.should-enqueue.sync-module' => static function (C $container): callable {
        return static function () use ($container): bool {
            return $container->get('paypal-pos.assets.should-enqueue.all')();
        };
    },
];
