<?php

declare(strict_types=1);

namespace Syde\PayPal\PointOfSale\Notices;

use Inpsyde\Modularity\Module\ExecutableModule;
use Inpsyde\Modularity\Module\ModuleClassNameIdTrait;
use Inpsyde\Modularity\Module\ServiceModule;
use Inpsyde\StateMachine\StateMachineInterface;
use Psr\Container\ContainerInterface as C;
use Syde\PayPal\PointOfSale\Notices\Notice\NoticeDelegator;

class NoticesModule implements ServiceModule, ExecutableModule
{
    use ModuleClassNameIdTrait;

    /**
     * @inheritDoc
     */
    public function services(): array
    {
        return require __DIR__ . '/../services.php';
    }

    /**
     * @inheritDoc
     */
    public function run(C $container): bool
    {
        if (!is_admin()) {
            return true;
        }

        add_action('admin_init', $container->get('paypal-pos.notices.dismiss-shared-links-repaired'));

        add_action(
            'admin_notices',
            static function () use ($container): void {
                $noticeDelegator = $container->get('paypal-pos.notices.notification.delegator');
                assert($noticeDelegator instanceof NoticeDelegator);

                $stateMachine = $container->get('inpsyde.state-machine');
                assert($stateMachine instanceof StateMachineInterface);

                $noticeDelegator->delegate(
                    $stateMachine->currentState()->name()
                );
            }
        );

        return true;
    }
}
