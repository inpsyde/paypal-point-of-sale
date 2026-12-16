<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Webhooks;

use Syde\Vendor\Zettle\Inpsyde\Queue\Queue\Job\Job;
use Syde\Vendor\Zettle\Inpsyde\Queue\Queue\Job\JobRepository;
use Syde\Vendor\Zettle\Nyholm\Psr7\Uri;
use Syde\Vendor\Zettle\Psr\Container\ContainerInterface as C;
use Syde\Vendor\Zettle\Psr\Log\LoggerInterface;
use Syde\Vendor\Zettle\Psr\Log\NullLogger;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Onboarding\OnboardingState;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\API\Webhooks\Entity\WebhookFactory;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Sync\Job\UnlinkProductJob;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Webhooks\Cli\WebhookCommand;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Webhooks\Handler\InventoryBalanceChangedHandler;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Webhooks\Handler\InventoryTrackingStartedHandler;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Webhooks\Handler\InventoryTrackingStoppedHandler;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Webhooks\Handler\LogHandler;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Webhooks\Handler\ProductDeletedHandler;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Webhooks\Handler\WebhookHandler;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Webhooks\Job\InventoryBalanceChangedJob;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Webhooks\Job\WebhookRegistrationJob;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Webhooks\Rest\RejectedWebhookLogger;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Webhooks\Rest\SignatureVerifier;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Webhooks\Rest\WebhookListenerEndpoint;
use Syde\Vendor\Zettle\Symfony\Component\Uid\Uuid;

$job = static function (string $type): string {
    return "paypal-pos.job.{$type}";
};

return [
    $job(InventoryBalanceChangedJob::TYPE) => static function (C $container): Job {
        return new InventoryBalanceChangedJob(
            $container->get('inpsyde.wc-lifecycle-events.products.toggle'),
            $container->get('inpsyde.queue.create-job-record')
        );
    },
    $job(WebhookRegistrationJob::TYPE) => static function (C $container): Job {
        return new WebhookRegistrationJob(
            $container->get('paypal-pos.webhook.register'),
            $container->get('paypal-pos.webhook.can-register'),
            $container->get('paypal-pos.webhook.on-registration-failed'),
            $container->get('paypal-pos.webhook.on-registration-succeeded')
        );
    },
    'paypal-pos.webhook.on-registration-failed' => static function (): callable {
        // A no-op that other modules extend.
        return static function (): void {
        };
    },
    'paypal-pos.webhook.on-registration-succeeded' => static function (): callable {
        // A no-op that other modules extend.
        return static function (): void {
        };
    },
    'paypal-pos.webhook.config' => static function (C $container): array {
        return [
            'uuid' => Uuid::v1(),
            'eventNames' => $container->get('paypal-pos.webhook.config.events'),
            'destination' => $container->get('paypal-pos.webhook.listener.url'),
            'contactEmail' => $container->get('paypal-pos.webhook.config.email'),

        ];
    },
    'paypal-pos.webhook.config.email' => static function (C $container): string {
        $fromEnv = getenv('IZETTLE_WEBHOOK_EMAIL');
        if ($fromEnv !== false) {
            return $fromEnv;
        }

        return 'zettle-webhooks@inpsyde.com';
    },
    'paypal-pos.webhook.config.events' => static function (): array {
        return [
            'ProductDeleted',
            'InventoryBalanceChanged',
            'InventoryTrackingStarted',
            'InventoryTrackingStopped',
            EventName::PURCHASE_CREATED,
        ];
    },
    'paypal-pos.webhook.listener.namespace' => static function (): string {
        return 'zettle/v1';
    },
    'paypal-pos.webhook.listener.route' => static function (): string {
        return '/webhook/listen';
    },
    'paypal-pos.webhook.listener.url' => static function (C $container): string {
        $namespace = $container->get('paypal-pos.webhook.listener.namespace');
        $route = $container->get('paypal-pos.webhook.listener.route');

        $url = str_replace(
            'http://',
            'https://',
            rest_url("{$namespace}{$route}")
        );

        $ngrokHost = getenv('NGROK_HOST');
        $host = parse_url($url, PHP_URL_HOST);
        if ($ngrokHost && $host) {
            $url = str_replace($host, $ngrokHost, $url);
        }

        return $url;
    },
    'paypal-pos.webhook.destination' => static function (C $container): string {
        // ZettleWebhookFactory parses stored and listed destinations with this Uri, so only this form
        // compares equal to them.
        return (string) new Uri($container->get('paypal-pos.webhook.listener.url'));
    },
    'paypal-pos.webhook.listener' => static function (C $container): WebhookListenerEndpoint {
        return new WebhookListenerEndpoint(
            $container->get('paypal-pos.webhook.logger'),
            $container->get('paypal-pos.sdk.api.webhooks.payload.factory'),
            ...$container->get('paypal-pos.webhook.handlers')
        );
    },
    'paypal-pos.webhook.rejection-logger' => static function (C $container): RejectedWebhookLogger {
        return new RejectedWebhookLogger(
            $container->get('paypal-pos.webhook.logger')
        );
    },
    'paypal-pos.webhook.verifier' => static function (C $container): SignatureVerifier {
        return new SignatureVerifier(
            $container->get('paypal-pos.webhook.signing-key')
        );
    },
    'paypal-pos.webhook.registration' => static function (C $container): WebhookRegistration {
        $webhookFactory = $container->get('paypal-pos.sdk.api.webhooks.factory');
        assert($webhookFactory instanceof WebhookFactory);

        return new WebhookRegistration(
            $webhookFactory->fromArray($container->get('paypal-pos.webhook.config')),
            $container->get('paypal-pos.sdk.api.webhooks'),
            $container->get('paypal-pos.webhook.storage'),
            $container->get('paypal-pos.webhook.logger')
        );
    },
    'paypal-pos.webhook.deletion' => static function (C $container): WebhookDeletion {
        return new WebhookDeletion(
            $container->get('paypal-pos.webhook.destination'),
            $container->get('paypal-pos.sdk.api.webhooks'),
            $container->get('paypal-pos.webhook.logger'),
            $container->get('paypal-pos.webhook.can-register')
        );
    },
    'paypal-pos.webhook.storage.option' => static function (C $container): string {
        return 'paypal-pos.webhook.listener';
    },
    'paypal-pos.webhook.storage' => static function (C $container): WebhookStorageInterface {
        return new WebhookStorage(
            $container->get('paypal-pos.sdk.api.webhooks.factory'),
            $container->get('paypal-pos.webhook.storage.container'),
            $container->get('paypal-pos.webhook.storage.option'),
            $container->get('paypal-pos.webhook.config')
        );
    },
    'paypal-pos.webhook.signing-key' => static function (C $container): string {
        $storage = $container->get('paypal-pos.webhook.storage');
        assert($storage instanceof WebhookStorageInterface);

        return $storage->signingKey();
    },
    'paypal-pos.webhook.registered-elsewhere' => static function (C $container): bool {
        $storage = $container->get('paypal-pos.webhook.storage');
        assert($storage instanceof WebhookStorageInterface);

        return $storage->isRegisteredForOtherDestination(
            $container->get('paypal-pos.webhook.destination')
        );
    },
    'paypal-pos.webhook.logger' => static function (C $container): LoggerInterface {
        return new NullLogger();
    },
    'paypal-pos.webhook.handlers.product-deleted' =>
        static function (C $container) use ($job): WebhookHandler {
            return new ProductDeletedHandler(
                $container->get($job(UnlinkProductJob::TYPE)),
                $container->get('paypal-pos.webhook.logger')
            );
        },
    'paypal-pos.webhook.handlers.inventory-balance-changed' =>
        static function (C $container) use ($job): WebhookHandler {
            return new InventoryBalanceChangedHandler(
                $container->get($job(InventoryBalanceChangedJob::TYPE)),
                $container->get('paypal-pos.webhook.logger'),
                $container->get('paypal-pos.sdk.id-map.variant'),
                $container->get('paypal-pos.sdk.api.inventory.locations'),
                $container->get('paypal-pos.sdk.integration-id')
            );
        },
    'paypal-pos.webhook.handlers' => static function (C $container): array {
        return [
            new LogHandler($container->get('paypal-pos.webhook.logger')),
            new InventoryTrackingStartedHandler(),
            new InventoryTrackingStoppedHandler(),
            $container->get('paypal-pos.webhook.handlers.inventory-balance-changed'),
        ];
    },
    'paypal-pos.webhook.register' => static function (C $container): callable {
        return static function () use ($container): void {
            $registration = $container->get('paypal-pos.webhook.registration');
            assert($registration instanceof WebhookRegistration);
            $registration->execute();
        };
    },
    'paypal-pos.webhook.delete' => static function (C $container): callable {
        return static function () use ($container): void {
            $deletion = $container->get('paypal-pos.webhook.deletion');
            assert($deletion instanceof WebhookDeletion);
            $deletion->execute();
        };
    },
    'paypal-pos.webhook.is-registration-pending' => static function (C $container): callable {
        return static function () use ($container): bool {
            $jobRepository = $container->get('inpsyde.queue.repository');
            assert($jobRepository instanceof JobRepository);

            return $jobRepository->count([WebhookRegistrationJob::TYPE]) > 0;
        };
    },
    'paypal-pos.webhook.can-register' => static function (C $container): callable {
        return static function () use ($container): bool {
            $noAuthStates = $container->get('paypal-pos.onboarding.no-auth-states');
            $stateMachine = $container->get('inpsyde.state-machine');
            return !in_array($stateMachine->currentState()->name(), $noAuthStates, true);
        };
    },
    'paypal-pos.webhook.is-onboarded' => static function (C $container): callable {
        return static function () use ($container): bool {
            return $container->get('inpsyde.state-machine')->currentState()->name()
                === OnboardingState::ONBOARDING_COMPLETED;
        };
    },
    'paypal-pos.webhook.cli' => static function (C $container): WebhookCommand {
        return new WebhookCommand(
            $container->get('paypal-pos.sdk.api.webhooks'),
            $container->get('paypal-pos.webhook.registration'),
            $container->get('paypal-pos.webhook.listener.url')
        );
    },
    'paypal-pos.webhook.bootstrap' => static function (C $container): Bootstrap {
        return new Bootstrap(
            $container->get('inpsyde.queue.enqueue-job'),
            $container->get('paypal-pos.webhook.delete'),
            $container->get('paypal-pos.webhook.is-onboarded')
        );
    },
];
