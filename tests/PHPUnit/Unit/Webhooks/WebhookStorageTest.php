<?php

declare(strict_types=1);

namespace Syde\PayPal\PointOfSale\Tests\Unit\Webhooks;

use Nyholm\Psr7\Uri;
use Syde\PayPal\PointOfSale\Container\WritableContainerInterface;
use Syde\PayPal\PointOfSale\PhpSdk\API\Webhooks\Entity\RegisteredZettleWebhook;
use Syde\PayPal\PointOfSale\PhpSdk\API\Webhooks\Entity\WebhookFactory;
use Syde\PayPal\PointOfSale\PhpSdk\API\Webhooks\Entity\ZettleWebhook;
use Syde\PayPal\PointOfSale\Test\MonkeryTestCase;
use Syde\PayPal\PointOfSale\Webhooks\WebhookStorage;

class WebhookStorageTest extends MonkeryTestCase
{
    private const OPTION_KEY = 'paypal-pos.webhook.listener';
    private const CURRENT_URL = 'https://new.example/webhook';
    private const OLD_URL = 'https://old.example/webhook';

    private function createContainer(array $initial = []): WritableContainerInterface
    {
        return new class ($initial) implements WritableContainerInterface {
            public function __construct(public array $data)
            {
            }

            public function get(string $id): mixed
            {
                return $this->data[$id];
            }

            public function has(string $id): bool
            {
                return array_key_exists($id, $this->data);
            }

            public function set(string $id, mixed $value): void
            {
                $this->data[$id] = $value;
            }

            public function unset(string $key): void
            {
                unset($this->data[$key]);
            }
        };
    }

    private function createTestee(WritableContainerInterface $container): WebhookStorage
    {
        return new WebhookStorage(
            $this->createStub(WebhookFactory::class),
            $container,
            self::OPTION_KEY,
            []
        );
    }

    /**
     * GIVEN a webhook that was created for a destination
     * WHEN it is persisted
     * THEN the stored entry contains the destination and the md5 hash of it
     */
    public function testPersistStoresDestinationAndItsHash(): void
    {
        $container = $this->createContainer();
        $webhook = new ZettleWebhook(
            'uuid-1',
            ['InventoryBalanceChanged'],
            new Uri(self::OLD_URL),
            'shop@example.com'
        );

        $this->createTestee($container)->persist($webhook);

        $stored = $container->data[self::OPTION_KEY];
        $this->assertSame(self::OLD_URL, $stored['destination']);
        $this->assertSame(md5(self::OLD_URL), $stored['destinationHash']);
    }

    /**
     * GIVEN a webhook registered at PayPal POS
     * WHEN it is persisted
     * THEN the stored entry also contains its signing key and status
     */
    public function testPersistStoresSigningKeyAndStatusOfRegisteredWebhook(): void
    {
        $container = $this->createContainer();
        $webhook = new RegisteredZettleWebhook(
            'uuid-1',
            ['InventoryBalanceChanged'],
            new Uri(self::OLD_URL),
            'shop@example.com',
            'ACTIVE',
            'secret-key'
        );

        $this->createTestee($container)->persist($webhook);

        $stored = $container->data[self::OPTION_KEY];
        $this->assertSame('secret-key', $stored['signingKey']);
        $this->assertSame('ACTIVE', $stored['status']);
        $this->assertSame(md5(self::OLD_URL), $stored['destinationHash']);
    }

    /**
     * GIVEN a webhook persisted for this site's URL
     * WHEN asked whether it is registered for another destination
     * THEN the answer is no
     */
    public function testPersistedWebhookIsNotRegisteredElsewhere(): void
    {
        $container = $this->createContainer();
        $testee = $this->createTestee($container);
        $testee->persist(new RegisteredZettleWebhook(
            'uuid-1',
            [],
            new Uri(self::CURRENT_URL),
            'shop@example.com',
            'ACTIVE',
            'secret-key'
        ));

        $this->assertFalse($testee->isRegisteredForOtherDestination(self::CURRENT_URL));
    }

    /**
     * GIVEN a site move whose search-replace rewrote the stored URL to the new URL
     * AND the stored hash still belongs to the old URL
     * WHEN asked whether it is registered for another destination
     * THEN the answer is yes
     */
    public function testRewrittenDestinationWithHashOfOldUrlIsRegisteredElsewhere(): void
    {
        $testee = $this->createTestee($this->createContainer([
            self::OPTION_KEY => [
                'destination' => self::CURRENT_URL,
                'destinationHash' => md5(self::OLD_URL),
                'signingKey' => 'secret-key',
            ],
        ]));

        $this->assertTrue($testee->isRegisteredForOtherDestination(self::CURRENT_URL));
    }

    /**
     * GIVEN a stored registration whose hash belongs to the current URL
     * WHEN asked whether it is registered for another destination
     * THEN the answer is no
     */
    public function testHashOfCurrentUrlIsNotRegisteredElsewhere(): void
    {
        $testee = $this->createTestee($this->createContainer([
            self::OPTION_KEY => [
                'destination' => self::CURRENT_URL,
                'destinationHash' => md5(self::CURRENT_URL),
                'signingKey' => 'secret-key',
            ],
        ]));

        $this->assertFalse($testee->isRegisteredForOtherDestination(self::CURRENT_URL));
    }

    /**
     * GIVEN a registration saved before hashes were stored
     * WHEN asked whether it is registered for another destination
     * THEN the plain stored destination is compared with the given one
     *
     * @dataProvider legacyRegistrationProvider
     */
    public function testLegacyRegistrationComparesPlainDestination(
        string $storedDestination,
        bool $expected
    ): void {

        $testee = $this->createTestee($this->createContainer([
            self::OPTION_KEY => [
                'destination' => $storedDestination,
                'signingKey' => 'secret-key',
            ],
        ]));

        $this->assertSame($expected, $testee->isRegisteredForOtherDestination(self::CURRENT_URL));
    }

    public function legacyRegistrationProvider(): array
    {
        return [
            'same url' => [self::CURRENT_URL, false],
            'other url' => [self::OLD_URL, true],
        ];
    }

    /**
     * GIVEN a registration saved before hashes were stored
     * WHEN the missing destination hash is added
     * THEN the md5 of the stored destination is written
     * AND the other stored keys are kept
     */
    public function testAddMissingDestinationHashStoresHashAndKeepsOtherKeys(): void
    {
        $container = $this->createContainer([
            self::OPTION_KEY => [
                'uuid' => 'uuid-1',
                'destination' => self::OLD_URL,
                'signingKey' => 'secret-key',
            ],
        ]);

        $this->createTestee($container)->addMissingDestinationHash();

        $this->assertSame(
            [
                'uuid' => 'uuid-1',
                'destination' => self::OLD_URL,
                'signingKey' => 'secret-key',
                'destinationHash' => md5(self::OLD_URL),
            ],
            $container->data[self::OPTION_KEY]
        );
    }

    /**
     * GIVEN a stored hash that no longer matches the stored destination
     * WHEN the missing destination hash is added
     * THEN the existing hash is left untouched
     */
    public function testAddMissingDestinationHashKeepsExistingMismatchingHash(): void
    {
        $container = $this->createContainer([
            self::OPTION_KEY => [
                'destination' => self::CURRENT_URL,
                'destinationHash' => md5(self::OLD_URL),
            ],
        ]);

        $this->createTestee($container)->addMissingDestinationHash();

        $this->assertSame(md5(self::OLD_URL), $container->data[self::OPTION_KEY]['destinationHash']);
    }

    /**
     * GIVEN the missing destination hash was already added once
     * WHEN it is added again
     * THEN the stored data does not change
     */
    public function testAddMissingDestinationHashIsIdempotent(): void
    {
        $container = $this->createContainer([
            self::OPTION_KEY => ['destination' => self::OLD_URL, 'signingKey' => 'secret-key'],
        ]);
        $testee = $this->createTestee($container);
        $testee->addMissingDestinationHash();
        $afterFirstRun = $container->data;

        $testee->addMissingDestinationHash();

        $this->assertSame($afterFirstRun, $container->data);
    }

    /**
     * GIVEN nothing usable to hash is stored
     * WHEN the missing destination hash is added
     * THEN nothing is written
     *
     * @dataProvider nothingToHashProvider
     */
    public function testAddMissingDestinationHashWritesNothingWithoutStringDestination(array $initial): void
    {
        $container = $this->createContainer($initial);

        $this->createTestee($container)->addMissingDestinationHash();

        $this->assertSame($initial, $container->data);
    }

    public function nothingToHashProvider(): array
    {
        return [
            'nothing stored' => [[]],
            'destination missing' => [[self::OPTION_KEY => ['signingKey' => 'secret-key']]],
            'destination is not a string' => [[self::OPTION_KEY => ['destination' => 12345]]],
            'stored value is not an array' => [[self::OPTION_KEY => 'garbage']],
        ];
    }

    /**
     * GIVEN a registration with a signing key is stored
     * WHEN the signing key is requested
     * THEN the stored key is returned
     */
    public function testSigningKeyReturnsStoredKey(): void
    {
        $testee = $this->createTestee($this->createContainer([
            self::OPTION_KEY => ['signingKey' => 'secret-key'],
        ]));

        $this->assertSame('secret-key', $testee->signingKey());
    }

    /**
     * GIVEN nothing usable is stored
     * WHEN the signing key is requested
     * THEN an empty string is returned
     *
     * @dataProvider withoutSigningKeyProvider
     */
    public function testSigningKeyIsEmptyWithoutUsableStoredKey(array $initial): void
    {
        $testee = $this->createTestee($this->createContainer($initial));

        $this->assertSame('', $testee->signingKey());
    }

    public function withoutSigningKeyProvider(): array
    {
        return [
            'nothing stored' => [[]],
            'stored value is not an array' => [[self::OPTION_KEY => 'garbage']],
            'key missing' => [[self::OPTION_KEY => ['destination' => self::OLD_URL]]],
            'key is not a string' => [[self::OPTION_KEY => ['signingKey' => 12345]]],
        ];
    }

    /**
     * GIVEN a stored entry with a signing key but without uuid and status
     * WHEN the signing key is requested
     * THEN the key is returned without an exception
     */
    public function testSigningKeyOfIncompleteEntryIsReturnedWithoutThrowing(): void
    {
        $factory = $this->createStub(WebhookFactory::class);
        $factory->method('fromArray')->willThrowException(new \InvalidArgumentException('incomplete'));
        $testee = new WebhookStorage(
            $factory,
            $this->createContainer([self::OPTION_KEY => ['signingKey' => 'secret-key']]),
            self::OPTION_KEY,
            []
        );

        $this->assertSame('secret-key', $testee->signingKey());
    }

    /**
     * GIVEN no registration is stored, or the stored data is not a registration
     * WHEN asked whether it is registered for another destination
     * THEN the answer is no
     *
     * @dataProvider notRegisteredProvider
     */
    public function testNotRegisteredIsNotRegisteredElsewhere(array $initial): void
    {
        $testee = $this->createTestee($this->createContainer($initial));

        $this->assertFalse($testee->isRegisteredForOtherDestination(self::CURRENT_URL));
    }

    public function notRegisteredProvider(): array
    {
        return [
            'nothing stored' => [[]],
            'entry without signing key' => [[
                self::OPTION_KEY => [
                    'destination' => self::OLD_URL,
                    'destinationHash' => md5(self::OLD_URL),
                ],
            ]],
            'entry with empty signing key' => [[
                self::OPTION_KEY => [
                    'destination' => self::OLD_URL,
                    'destinationHash' => md5(self::OLD_URL),
                    'signingKey' => '',
                ],
            ]],
            'stored value is not an array' => [[self::OPTION_KEY => 'garbage']],
        ];
    }
}
