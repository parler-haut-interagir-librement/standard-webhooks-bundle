<?php

declare(strict_types=1);

namespace Phil\StandardWebhooksBundle\Tests\Unit\Infrastructure;

use Phil\StandardWebhooks\Exception\InvalidWebhookValue;
use Phil\StandardWebhooks\HmacSecret;
use Phil\StandardWebhooks\Signer;
use Phil\StandardWebhooksBundle\Application\SigningKeys;
use Phil\StandardWebhooksBundle\Infrastructure\Http\DeliveryFailed;
use Phil\StandardWebhooksBundle\Infrastructure\Webhook\GuardedWebhookTransport;
use Phil\StandardWebhooksBundle\Infrastructure\Webhook\StandardWebhooksRequestSigner;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Webhook\Server\HeadersConfigurator;
use Symfony\Component\Webhook\Server\JsonBodyConfigurator;
use Symfony\Component\Webhook\Server\NativeJsonPayloadSerializer;
use Symfony\Component\Webhook\Server\SignatureFormat;
use Symfony\Component\Webhook\Server\Transport;
use Symfony\Component\Webhook\Server\TransportInterface;
use Symfony\Component\Webhook\Subscriber;

/**
 * The guard around the component's own transport, which sends through a mock client.
 */
#[CoversClass(GuardedWebhookTransport::class)]
final class GuardedWebhookTransportTest extends TestCase
{
    private const string SECRET = StandardWebhooksRequestSigner::SUBSCRIBER_SECRET;

    public function testTheCanonicalUrlIsHandedOnWithTheSubscribersSecret(): void
    {
        $sent = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$sent): MockResponse {
            $sent[] = [$method, $url, $options];

            return new MockResponse('', ['http_code' => 204]);
        });

        new GuardedWebhookTransport($this->transport($client))->send(new Subscriber('HTTPS://Hooks.Example:443/hook?a=1', self::SECRET), $this->event());

        self::assertCount(1, $sent);
        [$method, $url, $options] = $sent[0];
        self::assertSame(['POST', 'https://hooks.example/hook?a=1', 0], [$method, $url, $options['max_redirects']]);
        self::assertIsArray($options['headers']);
        self::assertContains('webhook-id: msg_1', $options['headers']);
        self::assertSame('{"timestamp":"2026-10-31T12:00:00Z","data":{"id":"inv_1"},"type":"invoice.paid"}', $options['body']);
    }

    public function testTheSubscriberHandedOnKeepsItsSecret(): void
    {
        $inner = new class implements TransportInterface {
            public ?Subscriber $subscriber = null;

            public function send(Subscriber $subscriber, RemoteEvent $event): void
            {
                $this->subscriber = $subscriber;
            }
        };

        new GuardedWebhookTransport($inner)->send(new Subscriber('https://hooks.example/hook', 'kept'), $this->event());

        self::assertSame(['https://hooks.example/hook', 'kept'], [$inner->subscriber?->getUrl(), $inner->subscriber?->getSecret()]);
    }

    /**
     * @return iterable<string, array{string, bool, bool, string}>
     */
    public static function refusedUrls(): iterable
    {
        $https = "the receiver's URL is not an https URL to a host name";
        $http = "the receiver's URL is not an http or https URL to a host name";

        yield 'plain http' => ['http://hooks.example/hook', false, false, $https];
        yield 'another scheme' => ['ftp://hooks.example/hook', true, false, $http];
        yield 'a dotted address' => ['https://169.254.169.254/latest', false, false, $https];
        yield 'a single number' => ['https://2130706433/', false, false, $https];
        yield 'IPv6' => ['https://[::1]/', false, false, $https];
        yield 'a single name' => ['https://metadata/', false, false, $https];
        yield 'credentials' => ['https://user:pass@hooks.example/', false, false, $https];
        yield 'localhost' => ['https://localhost/hook', false, false, $https];
        yield 'under localhost' => ['http://app.localhost/hook', true, false, $http];
        $port = "the receiver's URL names a port that is not allowed";

        yield 'another port' => ['https://hooks.example:8443/hook', false, false, $port];
        yield 'the port of SSH' => ['https://hooks.example:22/', false, false, $port];
        yield 'the port of Redis' => ['https://hooks.example:6379/', false, false, $port];
        yield 'another port over plain http' => ['http://hooks.example:8080/hook', true, true, $port];
        yield 'a host that ends as localhost does' => ['http://notlocalhost.example:8000/hook', true, true, $port];
        yield 'not a URL' => ['hooks.example/hook', false, false, $https];
    }

    #[DataProvider('refusedUrls')]
    public function testAUrlWebhookSenderRefusesIsRefusedBeforeAnyRequest(string $url, bool $allowPlainHttp, bool $allowLocalhost, string $reason): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => self::fail('A refused URL was sent to.'));

        try {
            new GuardedWebhookTransport($this->transport($client), $allowPlainHttp, $allowLocalhost)->send(new Subscriber($url, self::SECRET), $this->event());
            self::fail('A refused URL was accepted.');
        } catch (DeliveryFailed $deliveryFailed) {
            self::assertSame([\sprintf('The webhook msg_1 was not sent: %s.', $reason), null, false], [$deliveryFailed->getMessage(), $deliveryFailed->status, $deliveryFailed->retryable]);
        }

        self::assertSame(0, $client->getRequestsCount());
    }

    public function testPlainHttpAndLocalhostAreSentToWhenAllowed(): void
    {
        $client = new MockHttpClient([new MockResponse('', ['http_code' => 200]), new MockResponse('', ['http_code' => 200])]);
        $transport = new GuardedWebhookTransport($this->transport($client), allowPlainHttp: true, allowLocalhost: true);

        $transport->send(new Subscriber('http://hooks.example/hook', self::SECRET), $this->event());
        $transport->send(new Subscriber('http://app.localhost/hook', self::SECRET), $this->event());

        self::assertSame(2, $client->getRequestsCount());
    }

    public function testTheAllowedPortsReplaceTheDefaultOnes(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse('', ['http_code' => 204]));
        $transport = new GuardedWebhookTransport($this->transport($client), allowedPorts: [8443]);

        $transport->send(new Subscriber('https://hooks.example:8443/hook', self::SECRET), $this->event());
        self::assertSame(1, $client->getRequestsCount());

        $this->expectException(DeliveryFailed::class);
        $transport->send(new Subscriber('https://hooks.example/hook', self::SECRET), $this->event());
    }

    public function testPlainHttpAndLocalhostAreRefusedByDefault(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => self::fail('A refused URL was sent to.'));
        $transport = new GuardedWebhookTransport($this->transport($client));

        foreach (['http://hooks.example/hook', 'https://localhost/hook', 'https://app.localhost/hook'] as $url) {
            try {
                $transport->send(new Subscriber($url, self::SECRET), $this->event());
                self::fail($url);
            } catch (DeliveryFailed) {
                self::assertSame(0, $client->getRequestsCount(), $url);
            }
        }
    }

    public function testAnAnswerOutsideTwoHundredsIsAFailure(): void
    {
        foreach ([200 => false, 299 => false, 302 => true, 404 => true, 408 => true, 429 => true, 500 => true] as $status => $fails) {
            try {
                new GuardedWebhookTransport($this->transport(new MockHttpClient(new MockResponse('', ['http_code' => $status, 'redirect_url' => 'https://hooks.example/elsewhere']))))->send(new Subscriber('https://hooks.example/hook?token=s3cr3t', self::SECRET), $this->event());
                self::assertFalse($fails, (string) $status);
            } catch (DeliveryFailed $deliveryFailed) {
                self::assertTrue($fails, (string) $status);
                self::assertSame([$status, 'msg_1', \sprintf('The webhook msg_1 was answered %d.', $status), \in_array($status, [408, 429, 500], true), null], [$deliveryFailed->status, $deliveryFailed->id->value, $deliveryFailed->getMessage(), $deliveryFailed->retryable, $deliveryFailed->getPrevious()]);
            }
        }
    }

    public function testTheWaitAReceiverAsksForIsGivenAndLogged(): void
    {
        $logger = new BufferingLogger();
        $answer = static fn (string $retryAfter): MockHttpClient => new MockHttpClient(new MockResponse('', ['http_code' => 503, 'response_headers' => ['Retry-After' => $retryAfter]]));
        $date = 'Tue, 03 Nov 2026 12:02:00 GMT';
        $clock = new MockClock('2026-11-03 12:00 UTC');

        self::assertSame(120, $this->failure(new GuardedWebhookTransport($this->transport($answer($date)), clock: $clock, logger: $logger))->retryAfter);
        self::assertSame([['notice', 'The webhook {id} was answered {status}: its receiver asks to retry after {retry_after} seconds.', ['id' => 'msg_1', 'status' => 503, 'retry_after' => 120]]], $logger->cleanLogs());
        self::assertSame(60, $this->failure(new GuardedWebhookTransport($this->transport($answer('60'))))->retryAfter);
        self::assertNull($this->failure(new GuardedWebhookTransport($this->transport($answer($date))))->retryAfter, 'A date is counted from the clock.');
    }

    /**
     * A receiver's secret in its path or its query, which the HTTP client writes into its errors, stays out of the
     * failure.
     */
    public function testNoAnswerIsAFailureWithoutTheReceiversSecret(): void
    {
        $client = new MockHttpClient(static fn (string $method, string $url): MockResponse => throw new TransportException(\sprintf('Timeout was reached for "%s".', $url)));

        try {
            new GuardedWebhookTransport($this->transport($client))->send(new Subscriber('https://hooks.example/catch/s3cr3t-path?token=s3cr3t-query', self::SECRET), $this->event());
            self::fail('An unanswered delivery succeeded.');
        } catch (DeliveryFailed $deliveryFailed) {
            self::assertSame(['The webhook msg_1 was not answered: Timeout was reached for "https://hooks.example/…".', null, true, null, TransportException::class], [$deliveryFailed->getMessage(), $deliveryFailed->status, $deliveryFailed->retryable, $deliveryFailed->getPrevious(), $deliveryFailed->cause]);
        }
    }

    public function testAnEventIdThatIsNoWebhookIdIsRefusedBeforeAnyRequest(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => self::fail('An invalid id was sent.'));

        try {
            new GuardedWebhookTransport($this->transport($client))->send(new Subscriber('https://hooks.example/hook', self::SECRET), new RemoteEvent('invoice.paid', 'evt 1', []));
            self::fail('An invalid id was accepted.');
        } catch (InvalidWebhookValue) {
            self::assertSame(0, $client->getRequestsCount());
        }
    }

    private function failure(GuardedWebhookTransport $transport): DeliveryFailed
    {
        try {
            $transport->send(new Subscriber('https://hooks.example/hook', self::SECRET), $this->event());
        } catch (DeliveryFailed $deliveryFailed) {
            return $deliveryFailed;
        }

        self::fail('The delivery was acknowledged.');
    }

    private function transport(MockHttpClient $client): Transport
    {
        $clock = new MockClock('2026-11-03 12:00');

        return new Transport(
            $client,
            new HeadersConfigurator(clock: $clock, format: SignatureFormat::Standard),
            new JsonBodyConfigurator(new NativeJsonPayloadSerializer(), SignatureFormat::Standard),
            new StandardWebhooksRequestSigner(new Signer(), new SigningKeys(HmacSecret::generate()), $clock),
        );
    }

    private function event(): RemoteEvent
    {
        return new RemoteEvent('invoice.paid', 'msg_1', ['timestamp' => '2026-10-31T12:00:00Z', 'data' => ['id' => 'inv_1']]);
    }
}
