<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Webhooks;

use Exception;
use Syde\Vendor\Zettle\Inpsyde\Modularity\Module\ExecutableModule;
use Syde\Vendor\Zettle\Inpsyde\Modularity\Module\ExtendingModule;
use Syde\Vendor\Zettle\Inpsyde\Modularity\Module\ModuleClassNameIdTrait;
use Syde\Vendor\Zettle\Inpsyde\Modularity\Module\ServiceModule;
use Syde\Vendor\Zettle\Psr\Container\ContainerInterface;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Container\WritableContainerInterface;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Webhooks\Rest\Endpoint;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Webhooks\Rest\RejectedWebhookLogger;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Webhooks\Rest\Verifier;
use WP_CLI;
use WP_REST_Request;
use WP_REST_Response;

class WebhookModule implements ServiceModule, ExtendingModule, ExecutableModule
{
    use ModuleClassNameIdTrait;

    /**
     * @inheritDoc
     */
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
            'init',
            function () use ($container) {
                $this->registerRestRoute($container);
            }
        );

        $this->registerRejectedWebhookLogger($container);

        add_action(
            'cli_init',
            static function () use ($container): void {
                try {
                    WP_CLI::add_command(
                        "zettle webhook",
                        $container->get('paypal-pos.webhook.cli')
                    );
                } catch (Exception $exception) {
                }
            }
        );

        $bootstrap = $container->get('paypal-pos.webhook.bootstrap');
        assert($bootstrap instanceof Bootstrap);

        $this->registerMigrations($container, $bootstrap);

        add_action(
            'paypal-point-of-sale.activate',
            static function () use ($bootstrap) {
                $bootstrap->activate();
            }
        );
        add_action(
            'paypal-point-of-sale.deactivate',
            static function () use ($bootstrap) {
                $bootstrap->deactivate();
            }
        );

        return true;
    }

    private function registerMigrations(ContainerInterface $container, Bootstrap $bootstrap): void
    {
        add_action(
            'paypal-point-of-sale.migrate',
            static function () use ($container): void {
                $storage = $container->get('paypal-pos.webhook.storage');
                assert($storage instanceof WebhookStorageInterface);
                $storage->addMissingDestinationHash();
            }
        );
        // On update, subscribe existing installs to newly added events. Registration calls the
        // PayPal POS API, so it only runs when the stored subscription is missing an event.
        add_action(
            'paypal-point-of-sale.migrate',
            function () use ($bootstrap, $container) {
                if ($this->missingWebhookEvents($container) !== []) {
                    $bootstrap->activate();
                }
            }
        );
    }

    /**
     * @return string[] Configured events the stored webhook subscription doesn't cover.
     */
    private function missingWebhookEvents(ContainerInterface $container): array
    {
        // Read the option directly: the storage resolves the listener URL through rest_url(),
        // which throws this early when pretty permalinks are on.
        $options = $container->get('paypal-pos.webhook.storage.container');
        assert($options instanceof WritableContainerInterface);
        $key = (string) $container->get('paypal-pos.webhook.storage.option');
        // Nothing stored yet: onboarding registers the webhook with the configured events.
        if (!$options->has($key)) {
            return [];
        }

        $stored = (array) $options->get($key);
        $subscribed = array_map('strval', (array) ($stored['eventNames'] ?? []));
        $configured = (array) $container->get('paypal-pos.webhook.config.events');

        return array_values(array_diff($configured, $subscribed));
    }

    /**
     * Register Listener Webhook Endpoint
     *
     * @param ContainerInterface $container
     */
    private function registerRestRoute(ContainerInterface $container): void
    {
        add_action(
            'rest_api_init',
            static function () use ($container) {
                $namespace = $container->get('paypal-pos.webhook.listener.namespace');
                $route = $container->get('paypal-pos.webhook.listener.route');

                $listenerEndpoint = $container->get('paypal-pos.webhook.listener');
                assert($listenerEndpoint instanceof Endpoint);

                $verifier = $container->get('paypal-pos.webhook.verifier');
                assert($verifier instanceof Verifier);

                register_rest_route(
                    $namespace,
                    $route,
                    [
                        'methods' => implode(',', $listenerEndpoint->methods()),
                        'callback' => [$listenerEndpoint, 'callback'],
                        'permission_callback' => [$verifier, 'verify'],
                    ]
                );
            }
        );
    }

    private function registerRejectedWebhookLogger(ContainerInterface $container): void
    {
        add_filter(
            'rest_post_dispatch',
            // phpcs:ignore Syde.Functions.ArgumentTypeDeclaration.NoArgumentType
            static function ($response, $server, $request) use ($container): mixed {
                if (!$response instanceof WP_REST_Response || !$request instanceof WP_REST_Request) {
                    return $response;
                }

                $namespace = $container->get('paypal-pos.webhook.listener.namespace');
                $route = $container->get('paypal-pos.webhook.listener.route');
                if ($request->get_route() !== "/{$namespace}{$route}") {
                    return $response;
                }

                $rejectionLogger = $container->get('paypal-pos.webhook.rejection-logger');
                assert($rejectionLogger instanceof RejectedWebhookLogger);
                $rejectionLogger->log($request, $response);

                return $response;
            },
            10,
            3
        );
    }
}
