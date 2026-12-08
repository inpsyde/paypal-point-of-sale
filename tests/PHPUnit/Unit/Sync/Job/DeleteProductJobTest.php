<?php

declare(strict_types=1);

namespace Syde\PayPal\PointOfSale\Tests\Unit\Sync\Job;

use Inpsyde\Queue\Queue\Job\Context;
use Inpsyde\Queue\Queue\Job\JobRecord;
use Inpsyde\Queue\Queue\Job\JobRepository;
use Mockery;
use Mockery\MockInterface;
use Psr\Log\LoggerInterface;
use Syde\PayPal\PointOfSale\PhpSdk\API\Products\Products;
use Syde\PayPal\PointOfSale\PhpSdk\Exception\AmbiguousIdException;
use Syde\PayPal\PointOfSale\PhpSdk\Exception\IdNotFoundException;
use Syde\PayPal\PointOfSale\PhpSdk\Map\OneToOneMapInterface;
use Syde\PayPal\PointOfSale\Sync\Job\DeleteProductJob;
use Syde\PayPal\PointOfSale\Sync\Job\UnlinkProductJob;
use Syde\PayPal\PointOfSale\Test\MonkeryTestCase;

class DeleteProductJobTest extends MonkeryTestCase
{
    private const PRODUCT_ID = 7;
    private const UUID = 'product-uuid';

    private MockInterface&OneToOneMapInterface $productMap;

    private MockInterface&Products $productsClient;

    private MockInterface&JobRepository $repository;

    private LoggerInterface $logger;

    /** @var list<array{0: string, 1: array}> */
    private array $createdRecords = [];

    private DeleteProductJob $sut;

    protected function setUp(): void
    {
        parent::setUp();

        $this->productMap = Mockery::mock(OneToOneMapInterface::class);
        $this->productsClient = Mockery::mock(Products::class);
        $this->repository = Mockery::mock(JobRepository::class);
        $this->logger = Mockery::mock(LoggerInterface::class)->shouldIgnoreMissing();

        $createdRecords = &$this->createdRecords;
        $this->sut = new DeleteProductJob(
            $this->productMap,
            $this->productsClient,
            static function (string $type, array $args) use (&$createdRecords): JobRecord {
                $createdRecords[] = [$type, $args];

                return Mockery::mock(JobRecord::class);
            }
        );
    }

    /**
     * GIVEN a PayPal POS product that is linked to several WooCommerce products
     * WHEN the deletion of one of them is executed
     * THEN the PayPal POS product is not deleted
     * AND only the link of that WooCommerce product is removed through an unlink job
     */
    public function testSharedUuidIsNotDeletedButUnlinked(): void
    {
        $this->productMap->allows('remoteId')->with(self::PRODUCT_ID)->andReturn(self::UUID);
        $this->productMap->allows('localId')->with(self::UUID)->andThrow(new AmbiguousIdException('shared'));
        $this->productsClient->shouldNotReceive('delete');
        $this->repository->expects('add')->once()->andReturn(true);

        $result = $this->sut->execute($this->context(), $this->repository, $this->logger);

        self::assertTrue($result);
        self::assertSame([[UnlinkProductJob::TYPE, ['localId' => self::PRODUCT_ID]]], $this->createdRecords);
    }

    /**
     * GIVEN a PayPal POS product that is linked to several WooCommerce products
     * WHEN a remote-only deletion is executed
     * THEN neither the PayPal POS product is deleted nor an unlink job is added
     */
    public function testSharedUuidWithRemoteOnlyDoesNothing(): void
    {
        $this->productMap->allows('remoteId')->with(self::PRODUCT_ID)->andReturn(self::UUID);
        $this->productMap->allows('localId')->with(self::UUID)->andThrow(new AmbiguousIdException('shared'));
        $this->productsClient->shouldNotReceive('delete');
        $this->repository->shouldNotReceive('add');

        $result = $this->sut->execute($this->context(['remoteOnly' => true]), $this->repository, $this->logger);

        self::assertTrue($result);
        self::assertSame([], $this->createdRecords);
    }

    /**
     * GIVEN a PayPal POS product that is linked to exactly one WooCommerce product
     * WHEN the deletion is executed
     * THEN the PayPal POS product is deleted
     * AND an unlink job is added
     */
    public function testUniqueUuidIsDeletedAndUnlinked(): void
    {
        $this->productMap->allows('remoteId')->with(self::PRODUCT_ID)->andReturn(self::UUID);
        $this->productMap->allows('localId')->with(self::UUID)->andReturn(self::PRODUCT_ID);
        $this->productsClient->expects('delete')->with(self::UUID, true)->once()->andReturn(true);
        $this->repository->expects('add')->once()->andReturn(true);

        $result = $this->sut->execute($this->context(), $this->repository, $this->logger);

        self::assertTrue($result);
        self::assertSame([[UnlinkProductJob::TYPE, ['localId' => self::PRODUCT_ID]]], $this->createdRecords);
    }

    /**
     * GIVEN a WooCommerce product without a PayPal POS product
     * WHEN the deletion is executed
     * THEN nothing is deleted and the job counts as done
     */
    public function testProductWithoutRemoteIdIsNotDeleted(): void
    {
        $this->productMap->allows('remoteId')->with(self::PRODUCT_ID)->andThrow(new IdNotFoundException('none'));
        $this->productsClient->shouldNotReceive('delete');
        $this->repository->shouldNotReceive('add');

        $result = $this->sut->execute($this->context(), $this->repository, $this->logger);

        self::assertTrue($result);
    }

    private function context(array $extra = []): Context
    {
        return Context::fromArray(['productId' => self::PRODUCT_ID] + $extra, 1);
    }
}
