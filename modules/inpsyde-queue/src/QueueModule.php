<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Inpsyde\Queue;

use Syde\Vendor\Zettle\Inpsyde\Modularity\Module\ExecutableModule;
use Syde\Vendor\Zettle\Inpsyde\Modularity\Module\ModuleClassNameIdTrait;
use Syde\Vendor\Zettle\Inpsyde\Modularity\Module\ServiceModule;
use Syde\Vendor\Zettle\Inpsyde\Queue\Cli\QueueCommand;
use Syde\Vendor\Zettle\Inpsyde\Queue\Processor\QueueProcessor;
use Syde\Vendor\Zettle\Inpsyde\Queue\Queue\Runner\Runner;
use Syde\Vendor\Zettle\Psr\Container\ContainerInterface;
use WP_CLI;
use WP_REST_Server;

class QueueModule implements ServiceModule, ExecutableModule
{
    use ModuleClassNameIdTrait;

    public function services(): array
    {
        return require __DIR__ . '/../services.php';
    }

    /**
     * phpcs:disable Syde.Functions.FunctionLength.TooLong
     */
    public function run(ContainerInterface $container): bool
    {
        $namespace = $container->get('inpsyde.queue.namespace');

        add_action(
            "{$namespace}.queue.add-job-record",
            $container->get('inpsyde.queue.add-job-record')
        );

        add_action(
            "{$namespace}.queue.create-job",
            $container->get('inpsyde.queue.enqueue-job'),
            10,
            3
        );

        add_action(
            'cli_init',
            static function () use ($container, $namespace): void {
                /** @noinspection PhpParamsInspection */
                WP_CLI::add_command(
                    "{$namespace} queue",
                    new QueueCommand($container->get('inpsyde.queue.processor'))
                );
            }
        );

        /**
         * Grab the Runner implementation and initialize it.
         * There is no need to rush here, so we'll just hook into 'init'
         */
        add_action(
            'init',
            static function () use ($container) {
                $queueProcessor = $container->get('inpsyde.queue.processor');
                assert($queueProcessor instanceof QueueProcessor);

                $runner = $container->get('inpsyde.queue.runner');
                assert($runner instanceof Runner);

                $runner->initialize($queueProcessor);
            }
        );

        add_action(
            'rest_api_init',
            static function () use ($container) {
                $processEndpoint = $container->get('inpsyde.queue.rest.v1.endpoint.process');

                register_rest_route(
                    $container->get('inpsyde.queue.rest.namespace'),
                    $processEndpoint->route(),
                    [
                        'methods' => WP_REST_Server::READABLE,
                        'callback' => [$processEndpoint, 'handleRequest'],
                        'permission_callback' => [$processEndpoint, 'permissionCallback'],
                        'args' => $processEndpoint->args(),
                    ]
                );
            }
        );

        return true;
    }
}
