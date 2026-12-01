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
use Phil\StandardWebhooksBundle\Infrastructure\Webhook\StandardWebhooksRequestSigner;
use Phil\StandardWebhooksBundle\PhilStandardWebhooksBundle;
use Phil\StandardWebhooksBundle\Tests\Functional\App\TestKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\HttpOptions;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Webhook\Server\RequestConfiguratorInterface;
use Symfony\Component\Webhook\Server\TransportInterface;
use Symfony\Component\Webhook\Subscriber;

/**
 * The Webhook component's `webhook.transport`, signed by the bundle: what it sends, the application's endpoint
 * verifies and processes, and the component's assertions see it.
 */
#[CoversClass(PhilStandardWebhooksBundle::class)]
#[CoversClass(GuardedWebhookTransport::class)]
#[CoversClass(StandardWebhooksRequestSigner::class)]
final class WebhookTransportTest extends FunctionalTestCase
{
    private const string URL = 'http://localhost/webhooks';

    /**
     * @var array<string, mixed>
     */
    private static array $configuration = ['webhook_transport' => true];

    /**
     * @var array<string, array<string, mixed>>
     */
    private static array $extensions = [];

    protected function setUp(): void
    {
        self::$configuration = ['webhook_transport' => true];
        self::$extensions = [];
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
     * The event's name is in the body, under the `type` the receiver requires and the signature covers, and in no
     * header; the payload stays at the root of the body.
     */
    public function testTheComponentPutsTheEventNameInTheSignedBody(): void
    {
        [$headers, $body] = $this->configured();

        self::assertArrayNotHasKey('Webhook-Event', $headers);
        self::assertSame(['data' => ['id' => 'inv_1'], 'type' => 'invoice.paid'], $body);
    }

    /**
     * @return iterable<string, array{array<string, array<string, mixed>>, bool, bool}>
     */
    public static function applicationSignatureFormats(): iterable
    {
        yield 'legacy, under framework.webhook' => [['framework' => ['webhook' => ['signature_format' => 'legacy']]], true, false];
        yield 'transitional, under webhook' => [['webhook' => ['signature_format' => 'transitional']], true, true];
        yield 'standard, under webhook' => [['webhook' => ['signature_format' => 'standard']], false, true];
    }

    /**
     * @param array<string, array<string, mixed>> $extensions
     */
    #[DataProvider('applicationSignatureFormats')]
    public function testTheApplicationsSignatureFormatWins(array $extensions, bool $eventHeader, bool $type): void
    {
        self::ensureKernelShutdown();
        self::$extensions = $extensions;
        self::bootKernel();

        [$headers, $body] = $this->configured();

        self::assertSame($eventHeader, \array_key_exists('Webhook-Event', $headers));
        self::assertSame($type, \array_key_exists('type', $body));
    }

    /**
     * At the legacy format the application chose, the body has no `type`: the receiver refuses the delivery.
     */
    public function testAtTheLegacyFormatTheReceiverRefusesTheDelivery(): void
    {
        self::ensureKernelShutdown();
        self::$extensions = ['framework' => ['webhook' => ['signature_format' => 'legacy']]];
        self::bootKernel();

        try {
            $this->transport()->send(new Subscriber(self::URL, StandardWebhooksRequestSigner::SUBSCRIBER_SECRET), new RemoteEvent('invoice.paid', 'msg_1', ['data' => ['id' => 'inv_1'], 'audience' => TestKernel::AUDIENCE]));
            self::fail('A delivery without a type was acknowledged.');
        } catch (DeliveryFailed $deliveryFailed) {
            self::assertSame(400, $deliveryFailed->status);
        }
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

    /**
     * Without `allow_private_networks`, the component's own `no_private_network` guards the client of the transport.
     */
    public function testTheComponentGuardsTheClientUnlessPrivateNetworksAreAllowed(): void
    {
        $this->bootWith(['webhook_transport' => true, 'allow_private_networks' => false]);

        self::assertInstanceOf(NoPrivateNetworkHttpClient::class, self::getContainer()->get('webhook.http_client'));

        $this->bootWith(['webhook_transport' => true]);

        self::assertFalse(self::getContainer()->has('webhook.http_client'));
    }

    /**
     * `localhost` passes the URL guard with `allow_localhost`, but resolves to a loopback address, which the client
     * refuses before anything is sent.
     */
    public function testAPrivateTargetIsRefusedThroughTheTransport(): void
    {
        $this->bootWith(['webhook_transport' => true, 'allow_private_networks' => false]);

        try {
            $this->transport()->send(new Subscriber(self::URL, StandardWebhooksRequestSigner::SUBSCRIBER_SECRET), $this->paid());
            self::fail('A loopback address was sent to.');
        } catch (DeliveryFailed $deliveryFailed) {
            self::assertSame([null, 'msg_1'], [$deliveryFailed->status, $deliveryFailed->id->value]);
            self::assertStringContainsString('is blocked', $deliveryFailed->getMessage());
        }

        self::assertSame([], $this->claimed());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function applicationGuards(): iterable
    {
        yield 'disabled' => [['no_private_network' => ['enabled' => false]]];
        yield 'disabled by false' => [['no_private_network' => false]];
        yield 'loopback allowed' => [['no_private_network' => ['allow_list' => ['127.0.0.0/8', '::1/128']]]];
    }

    /**
     * @param array<string, mixed> $webhook
     */
    #[DataProvider('applicationGuards')]
    public function testTheApplicationsGuardWins(array $webhook): void
    {
        $this->bootWith(['webhook_transport' => true, 'allow_private_networks' => false], ['webhook' => $webhook]);

        $this->transport()->send(new Subscriber(self::URL, StandardWebhooksRequestSigner::SUBSCRIBER_SECRET), $this->paid());

        self::assertSame(['msg_1'], $this->claimed());
    }

    public function testTheComponentIsLeftAsItIsByDefault(): void
    {
        self::ensureKernelShutdown();
        self::$configuration = [];
        self::bootKernel();

        self::assertFalse(self::getContainer()->has(GuardedWebhookTransport::class));
        self::assertFalse(self::getContainer()->has(StandardWebhooksRequestSigner::class));
        self::assertNotInstanceOf(StandardWebhooksRequestSigner::class, self::getContainer()->get('webhook.signer'));
        self::assertArrayHasKey('Webhook-Event', $this->configured()[0], "The component's own format is left as it is.");
    }

    /**
     * @param array<array-key, mixed> $options
     */
    #[Override]
    protected static function createKernel(array $options = []): KernelInterface
    {
        return new TestKernel('test', true, self::$configuration, self::$extensions);
    }

    /**
     * The headers and the decoded body the component's own configurators give a delivery of `invoice.paid`.
     *
     * @return array{array<array-key, mixed>, array<array-key, mixed>}
     */
    private function configured(): array
    {
        $event = new RemoteEvent('invoice.paid', 'msg_1', ['data' => ['id' => 'inv_1']]);
        $options = new HttpOptions();
        foreach (['webhook.headers_configurator', 'webhook.body_configurator.json'] as $id) {
            $this->service($id, RequestConfiguratorInterface::class)->configure($event, StandardWebhooksRequestSigner::SUBSCRIBER_SECRET, $options);
        }

        $request = $options->toArray();
        $headers = $request['headers'] ?? [];
        $body = json_decode(\is_string($request['body'] ?? null) ? $request['body'] : 'null', true, 8, \JSON_THROW_ON_ERROR);
        self::assertIsArray($headers);
        self::assertIsArray($body);

        return [$headers, $body];
    }

    /**
     * @param array<string, mixed>                $configuration
     * @param array<string, array<string, mixed>> $extensions
     */
    private function bootWith(array $configuration, array $extensions = []): void
    {
        self::ensureKernelShutdown();
        self::$configuration = $configuration;
        self::$extensions = $extensions;
        self::bootKernel();
        $entityManager = $this->service('doctrine.orm.entity_manager', EntityManagerInterface::class);
        foreach (new SchemaTool($entityManager)->getCreateSchemaSql([]) as $sql) {
            $this->connection()->executeStatement($sql);
        }
    }

    private function paid(): RemoteEvent
    {
        return new RemoteEvent('invoice.paid', 'msg_1', ['timestamp' => '2026-10-31T12:00:00Z', 'data' => ['id' => 'inv_1'], 'audience' => TestKernel::AUDIENCE]);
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
