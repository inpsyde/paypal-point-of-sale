<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\OrderSync\Job;

use Syde\Vendor\Zettle\Inpsyde\Queue\Queue\Job\ContextInterface;
use Syde\Vendor\Zettle\Inpsyde\Queue\Queue\Job\Job;
use Syde\Vendor\Zettle\Inpsyde\Queue\Queue\Job\JobRepository;
use Syde\Vendor\Zettle\Psr\Log\LoggerInterface;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\OrderSync\Order\PurchaseFilter;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\OrderSync\Order\PurchaseOrderFactory;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\OrderSync\Order\PurchaseRefundFactory;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\API\Purchases\Purchases;
use Throwable;

class CreateOrderJob implements Job
{
    public const TYPE = 'webhook-purchase-created';

    private Purchases $purchases;

    private PurchaseOrderFactory $orderFactory;

    private PurchaseRefundFactory $refundFactory;

    private bool $enabled;

    private PurchaseFilter $filter;

    public function __construct(
        Purchases $purchases,
        PurchaseOrderFactory $orderFactory,
        PurchaseRefundFactory $refundFactory,
        bool $enabled,
        PurchaseFilter $filter
    ) {

        $this->purchases = $purchases;
        $this->orderFactory = $orderFactory;
        $this->refundFactory = $refundFactory;
        $this->enabled = $enabled;
        $this->filter = $filter;
    }

    public function type(): string
    {
        return self::TYPE;
    }

    public function isUnique(): bool
    {
        return true;
    }

    public function execute(
        ContextInterface $context,
        JobRepository $repository,
        LoggerInterface $logger
    ): bool {

        $args = $context->args();
        $uuid = (string) ($args->purchaseUuid ?? '');
        // Also drops jobs queued before order sync was switched off.
        if ($uuid === '' || !$this->enabled) {
            return true;
        }

        try {
            $purchase = $this->purchases->read($uuid);
            if (!$this->filter->allows($purchase)) {
                return true;
            }

            if ($purchase->isRefund()) {
                $this->refundFactory->createRefund($purchase);

                return true;
            }

            // Orders store the purchase's short UUID; the webhook sends the dashed one.
            if (!$this->orderFactory->orderExists($purchase->uuid())) {
                $orderId = $this->orderFactory->createOrder($purchase);
                $this->refundFactory->linkOrphanRefunds($purchase->uuid(), $orderId);
            }

            return true;
        } catch (Throwable $throwable) {
            // Returning false lets the queue retry with its backoff; a throw would drop the job.
            $logger->error(sprintf('CreateOrderJob failed for purchase %s: %s', $uuid, $throwable->getMessage()));

            return false;
        }
    }
}
