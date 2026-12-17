<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Sync\Job;

use Syde\Vendor\Zettle\Inpsyde\Queue\ExceptionLoggingTrait;
use Syde\Vendor\Zettle\Inpsyde\Queue\Queue\Job\ContextInterface;
use Syde\Vendor\Zettle\Inpsyde\Queue\Queue\Job\Job;
use Syde\Vendor\Zettle\Inpsyde\Queue\Queue\Job\JobRepository;
use Syde\Vendor\Zettle\Psr\Log\LoggerInterface;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\API\Products\Products;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\Exception\IdNotFoundException;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\Exception\ZettleRestException;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\Map\OneToOneMapInterface;

class DeleteProductJob implements Job
{
    use ExceptionLoggingTrait;

    public const TYPE = 'delete-product';

    private Products $productsClient;

    private OneToOneMapInterface $productMap;

    /**
     * @var callable
     */
    private $createJobRecord;

    /**
     * DeleteProductJob constructor.
     *
     * @param Products $productsClient
     */
    public function __construct(
        OneToOneMapInterface $productMap,
        Products $productsClient,
        callable $createJobRecord
    ) {

        $this->productMap = $productMap;
        $this->productsClient = $productsClient;
        $this->createJobRecord = $createJobRecord;
    }

    /**
     * @inheritDoc
     */
    public function execute(
        ContextInterface $context,
        JobRepository $repository,
        LoggerInterface $logger
    ): bool {

        $args = $context->args();
        $productId = (int) $args->productId;
        $remoteOnly = property_exists($args, 'remoteOnly')
            ? (bool) $args->remoteOnly
            : false;

        if (!$productId) {
            $logger->warning("Cannot delete product: Invalid local ID");

            return true;
        }

        try {
            $uuid = $this->productMap->remoteId($productId);
        } catch (IdNotFoundException $exception) {
            $logger->info("Remote UUID of product with ID {$productId} not found");

            return true;
        }

        if ($this->productMap->isLinkedToAnotherLocalId($uuid, $productId)) {
            $logger->warning(
                sprintf(
                    'Not deleting PayPal Point of Sale product %s of product %d, because more than one '
                    . 'WooCommerce product is linked to it.',
                    $uuid,
                    $productId
                )
            );
            if (!$remoteOnly) {
                $this->enqueueUnlink($productId, $repository);
            }

            return true;
        }

        try {
            $this->productsClient->delete($uuid, !$remoteOnly);
        } catch (ZettleRestException $exception) {
            $this->logException($exception, $logger);

            return false;
        }
        if (!$remoteOnly) {
            /**
             * Enqueue a job that unlinks the id-map entry for this product.
             * This is technically redundant since we expect the REST client to trigger
             * the appropriate listeners to perform this sort of cleanup but better safe than sorry
             */
            $this->enqueueUnlink($productId, $repository);
        }

        $logger->info(
            sprintf(
                "The Product %s|%s was successfully deleted from PayPal Point of Sale Backoffice.",
                $productId,
                $uuid
            )
        );

        return true;
    }

    private function enqueueUnlink(int $productId, JobRepository $repository): void
    {
        $repository->add(
            ($this->createJobRecord)(
                UnlinkProductJob::TYPE,
                [
                    'localId' => $productId,
                ]
            )
        );
    }

    /**
     * @inheritDoc
     */
    public function isUnique(): bool
    {
        return true;
    }

    /**
     * @inheritDoc
     */
    public function type(): string
    {
        return self::TYPE;
    }
}
