<?php

declare(strict_types=1);

namespace Phil\StandardWebhooksBundle\Tests\Functional;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use LogicException;
use Override;
use Phil\StandardWebhooksBundle\Infrastructure\Doctrine\ProcessedWebhookTable;
use Phil\StandardWebhooksBundle\Infrastructure\Http\DeliveryFailed;
use Phil\StandardWebhooksBundle\Infrastructure\Webhook\GuardedWebhookTransport;
use Phil\StandardWebhooksBundle\Infrastructure\Webhook\GuardWebhookClientPass;
use Phil\StandardWebhooksBundle\Infrastructure\Webhook\StandardWebhooksRequestSigner;
use Phil\StandardWebhooksBundle\PhilStandardWebhooksBundle;
use Phil\StandardWebhooksBundle\Tests\Functional\App\TestKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Webhook\Server\TransportInterface;
use Symfony\Component\Webhook\Subscriber;

/**
 * The Webhook component's `webhook.transport`, signed by the bundle: what it sends, the application's endpoint
 * verifies and processes, and the component's assertions see it.
 */
#[CoversClass(PhilStandardWebhooksBundle::class)]
#[CoversClass(GuardedWebhookTransport::class)]
#[CoversClass(StandardWebhooksRequestSigner::class)]
#[CoversClass(GuardWebhookClientPass::class)]
final class WebhookTransportTest extends FunctionalTestCase
{
    private const string URL = 'http://localhost/webhooks';

    /**
     * @var array<string, mixed>
     */
    private static array $configuration = ['webhook_transport' => true];

    protected function setUp(): void
    {
        self::$configuration = ['webhook_transport' => true];
        parent::setUp();
        $entityManager = $this->service('doctrine.orm.entity_manager', EntityManagerInterface::class);
        foreach (new SchemaTool($entityManager)->getCreateSchemaSql([]) as $sql) {
            $this->connection()->executeStatement($sql);
        }
    }

    public function testWhatTheTransportSendsTheReceiverProcessesAndTheAssertionsSee(): void
    {
        $payload = ['timestamp' => '2026-10-31T12:00:00Z', 'data' => ['id' => 'inv_1'], 'audience' => TestKernel::AUDIENCE];

        $this->transport()->send(new Subscriber(self::URL, StandardWebhooksRequestSigner::SUBSCRIBER_SECRET), new RemoteEvent('invoice.paid', 'msg_1', $payload));

        self::assertSame(['msg_1'], $this->claimed());
        self::assertWebhookCount(1);
        self::assertWebhookSent(self::URL, 'invoice.paid', $payload);
    }

    /**
     * The component records a delivery before the guard refuses it, as it records one the receiver refuses.
     */
    public function testARefusedDeliveryIsSeenAndFails(): void
    {
        $payload = ['timestamp' => '2026-10-31T12:00:00Z', 'data' => ['id' => 'inv_1'], 'audience' => TestKernel::AUDIENCE];

        try {
            $this->transport()->send(new Subscriber('http://LOCALHOST/webhooks', StandardWebhooksRequestSigner::SUBSCRIBER_SECRET), new RemoteEvent('invoice.voided', 'msg_2', $payload));
            self::fail('An unprocessed delivery was acknowledged.');
        } catch (DeliveryFailed $deliveryFailed) {
            self::assertSame([422, 'msg_2'], [$deliveryFailed->status, $deliveryFailed->id->value]);
        }

        try {
            $this->transport()->send(new Subscriber('http://127.0.0.1/webhooks', StandardWebhooksRequestSigner::SUBSCRIBER_SECRET), new RemoteEvent('invoice.paid', 'msg_3', $payload));
            self::fail('An IP address was sent to.');
        } catch (DeliveryFailed $deliveryFailed) {
            self::assertSame([null, false], [$deliveryFailed->status, $deliveryFailed->retryable]);
        }

        self::assertSame([], $this->claimed());
        self::assertWebhookSent('http://LOCALHOST/webhooks', 'invoice.voided');
        self::assertWebhookSent('http://127.0.0.1/webhooks', 'invoice.paid');
        self::assertWebhookNotSent(self::URL);
    }

    public function testASubscriberWithASecretOfItsOwnIsRefused(): void
    {
        $this->expectException(LogicException::class);

        $this->transport()->send(new Subscriber(self::URL, TestKernel::HMAC_SECRET), new RemoteEvent('invoice.paid', 'msg_1', []));
    }

    public function testTheClientIsGuardedUnlessPrivateNetworksAreAllowed(): void
    {
        self::ensureKernelShutdown();
        self::$configuration = ['webhook_transport' => true, 'allow_private_networks' => false];
        self::bootKernel();

        self::assertInstanceOf(NoPrivateNetworkHttpClient::class, self::getContainer()->get(GuardWebhookClientPass::CLIENT));
        self::assertFalse(self::getContainer()->has('webhook.http_client'));

        self::ensureKernelShutdown();
        self::$configuration = ['webhook_transport' => true];
        self::bootKernel();

        self::assertFalse(self::getContainer()->has(GuardWebhookClientPass::CLIENT));
    }

    public function testTheComponentIsLeftAsItIsByDefault(): void
    {
        self::ensureKernelShutdown();
        self::$configuration = [];
        self::bootKernel();

        self::assertFalse(self::getContainer()->has(GuardedWebhookTransport::class));
        self::assertFalse(self::getContainer()->has(StandardWebhooksRequestSigner::class));
        self::assertNotInstanceOf(StandardWebhooksRequestSigner::class, self::getContainer()->get('webhook.signer'));
    }

    /**
     * @param array<array-key, mixed> $options
     */
    #[Override]
    protected static function createKernel(array $options = []): KernelInterface
    {
        return new TestKernel('test', true, self::$configuration);
    }

    private function transport(): TransportInterface
    {
        return $this->service('webhook.transport', TransportInterface::class);
    }

    /**
     * @return list<string>
     */
    private function claimed(): array
    {
        /** @var list<string> */
        return $this->connection()->fetchFirstColumn(\sprintf('SELECT id FROM %s ORDER BY id', ProcessedWebhookTable::NAME));
    }

    private function connection(): Connection
    {
        return $this->service('doctrine.dbal.default_connection', Connection::class);
    }
}
