<?php

declare(strict_types=1);

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Required inside a module method, so these variables are local.

namespace Syde\Vendor\Zettle\Inpsyde\StateMachine;

use Syde\Vendor\Zettle\Inpsyde\StateMachine\Event\AggregateProvider;
use Syde\Vendor\Zettle\Inpsyde\StateMachine\Event\EventDispatcher;
use Syde\Vendor\Zettle\Inpsyde\StateMachine\Event\ListenerProvider;
use Syde\Vendor\Zettle\Inpsyde\StateMachine\Event\StateAwareListenerProvider;
use Syde\Vendor\Zettle\Inpsyde\StateMachine\Event\TransitionAwareListenerProvider;
use Syde\Vendor\Zettle\Inpsyde\StateMachine\Guard\ContainerAwareGuard;
use Syde\Vendor\Zettle\Inpsyde\StateMachine\Guard\GuardInterface;
use Syde\Vendor\Zettle\Inpsyde\StateMachine\Initializer\ContainerInitializer;
use Syde\Vendor\Zettle\Inpsyde\StateMachine\Initializer\InitializerInterface;
use Syde\Vendor\Zettle\Inpsyde\StateMachine\Initializer\StateQueryInitializer;
use Syde\Vendor\Zettle\Inpsyde\StateMachine\Loader\ContainerLoader;
use Syde\Vendor\Zettle\Inpsyde\StateMachine\Loader\LoaderInterface;
use Syde\Vendor\Zettle\Psr\Container\ContainerInterface as C;
use Syde\Vendor\Zettle\Psr\EventDispatcher\ListenerProviderInterface;

if (!defined('ABSPATH')) {
    exit;
}

$wire = static function (string ...$parts): callable {
    $class = array_shift($parts);

    return static function (C $container) use ($class, $parts): object {
        return new $class(
            ...array_map(
                static function (string $key) use ($container): mixed {
                    return $container->get($key);
                },
                $parts
            )
        );
    };
};

$scalar = static function (mixed $thing): callable {
    return static function () use ($thing): mixed {
        return $thing;
    };
};

return [
    'inpsyde.state-machine.namespace' => $scalar('inpsyde'),
    'inpsyde.state-machine' => static function (C $container): StateMachineInterface {
        $stateMachine = $container->get('inpsyde.state-machine.implementation');
        $loader = $container->get('inpsyde.state-machine.loader');
        assert($loader instanceof LoaderInterface);

        return $loader->load($stateMachine);
    },
    'inpsyde.state-machine.implementation' => $wire(
        StateMachine::class,
        'inpsyde.state-machine.events'
    ),
    'inpsyde.state-machine.events.listener-provider.state-aware' =>
        static function (C $container): StateAwareListenerProvider {
            return new StateAwareListenerProvider();
        },
    'inpsyde.state-machine.events.listener-provider.transition-aware' =>
        static function (C $container): TransitionAwareListenerProvider {
            return new TransitionAwareListenerProvider();
        },
    'inpsyde.state-machine.events.listener-provider.internal' =>
        static function (C $container): ListenerProvider {
            return new ListenerProvider();
        },
    'inpsyde.state-machine.events.listener-provider' =>
        static function (C $container): ListenerProviderInterface {
            $provider = new AggregateProvider();
            $provider->addProvider($container->get('inpsyde.state-machine.events.listener-provider.internal'));
            $provider->addProvider(
                $container->get('inpsyde.state-machine.events.listener-provider.state-aware')
            );
            $provider->addProvider(
                $container->get('inpsyde.state-machine.events.listener-provider.transition-aware')
            );

            return $provider;
        },
    'inpsyde.state-machine.events' => static function (C $container): EventDispatcher {
        return new EventDispatcher(
            $container->get('inpsyde.state-machine.events.listener-provider')
        );
    },
    'inpsyde.state-machine.initializer.state-query' => $wire(StateQueryInitializer::class),
    'inpsyde.state-machine.initializer' => static function (C $container): InitializerInterface {
        return new ContainerInitializer(
            $container->get('inpsyde.state-machine.namespace'),
            $container,
            $container->get('inpsyde.state-machine.initializer.state-query')
        );
    },
    'inpsyde.state-machine.loader' => static function (C $container): LoaderInterface {
        return new ContainerLoader(
            $container->get('inpsyde.state-machine.namespace'),
            $container->get('inpsyde.state-machine.initializer'),
            $container
        );
    },
    'inpsyde.state-machine.guards.container-aware' =>
        static function (C $container): GuardInterface {
            return new ContainerAwareGuard(
                $container->get('inpsyde.state-machine.namespace'),
                $container
            );
        },
];
