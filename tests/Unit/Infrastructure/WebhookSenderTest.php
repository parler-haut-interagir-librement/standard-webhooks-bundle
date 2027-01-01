<?php

declare(strict_types=1);

namespace Phil\StandardWebhooksBundle\Tests\Unit\Infrastructure;

use ArrayObject;
use DateTimeImmutable;
use LogicException;
use Phil\StandardWebhooks\Exception\WebhookException;
use Phil\StandardWebhooks\Exception\WebhookRejected;
use Phil\StandardWebhooks\FixedKeys;
use Phil\StandardWebhooks\HmacSecret;
use Phil\StandardWebhooks\Signer;
use Phil\StandardWebhooks\Tolerance;
use Phil\StandardWebhooks\WebhookHeaders;
use Phil\StandardWebhooks\WebhookId;
use Phil\StandardWebhooks\WebhookReceiver;
use Phil\StandardWebhooksBundle\Application\SigningKeys;
use Phil\StandardWebhooksBundle\Application\SigningKeySource;
use Phil\StandardWebhooksBundle\Infrastructure\Http\DeliveryFailed;
use Phil\StandardWebhooksBundle\Infrastructure\Http\WebhookSender;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use RuntimeException;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

#[CoversClass(WebhookSender::class)]
#[CoversClass(DeliveryFailed::class)]
final class WebhookSenderTest extends TestCase
{
    private const string BODY = '{"type":"invoice.paid","timestamp":"2026-10-31T12:00:00Z","data":{}}';

    // The tests send to hooks.example, which resolves to nothing: those not about the private-network guard allow
    // private networks, so that no lookup decides them.

    public function testADeliveryIsSignedAndPosted(): void
    {
        $current = HmacSecret::generate();
        $old = HmacSecret::generate();
        $sent = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$sent): MockResponse {
            $sent[] = [$method, $url, $options];

            return new MockResponse('', ['http_code' => 204]);
        });
        $now = new DateTimeImmutable('2026-11-03 12:00');
        $id = new WebhookSender($client, new Signer(), new SigningKeys($current, $old), $this->clock($now), 2.5, allowPrivateNetworks: true)->send('https://hooks.example/hook', self::BODY, headers: ['X-Tenant' => 'a']);

        self::assertMatchesRegularExpression('/^msg_/', $id->value);
        self::assertCount(1, $sent);
        [$method, $url, $options] = $sent[0];
        self::assertSame(['POST', 'https://hooks.example/hook', self::BODY, 0, 2.5, 2.5], [$method, $url, $options['body'], $options['max_redirects'], $options['timeout'], $options['max_duration']]);
        $headers = $this->headers($options['headers']);
        self::assertSame(['application/json', 'a', $id->value, (string) $now->getTimestamp()], [$headers['content-type'], $headers['x-tenant'], $headers['webhook-id'], $headers['webhook-timestamp']]);
        self::assertSame(2, substr_count($headers['webhook-signature'], 'v1,'));

        $received = new WebhookReceiver(new FixedKeys($old), Tolerance::ofSeconds(60))->receive(WebhookHeaders::fromStrings($headers['webhook-id'], $headers['webhook-timestamp'], $headers['webhook-signature']), self::BODY, $now);
        self::assertSame($id->value, $received->id->value);
    }

    public function testARetryKeepsItsIdAndTheSignatureHeadersWin(): void
    {
        $sent = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$sent): MockResponse {
            $sent[] = $options;

            return new MockResponse('', ['http_code' => 200]);
        });
        $id = WebhookId::fromString('msg_1');

        self::assertSame($id, new WebhookSender($client, new Signer(), new SigningKeys(HmacSecret::generate()), new NativeClock(), allowPrivateNetworks: true)->send('https://hooks.example/hook', self::BODY, $id, ['webhook-id' => 'msg_forged', 'Content-Type' => 'text/plain']));
        $headers = $this->headers($sent[0]['headers']);
        self::assertSame(['msg_1', 'text/plain', 10.0, 10.0], [$headers['webhook-id'], $headers['content-type'], $sent[0]['timeout'], $sent[0]['max_duration']]);
        self::assertEqualsWithDelta(time(), (int) $headers['webhook-timestamp'], 5);
    }

    public function testAnAnswerOutsideTwoHundredsIsAFailure(): void
    {
        foreach ([199 => false, 200 => true, 299 => true, 300 => false, 404 => false, 407 => false, 408 => false, 409 => false, 428 => false, 429 => false, 499 => false, 500 => false, 503 => false] as $status => $acknowledged) {
            $sender = new WebhookSender(new MockHttpClient(new MockResponse('', ['http_code' => $status])), new Signer(), new SigningKeys(HmacSecret::generate()), new NativeClock(), allowPrivateNetworks: true);

            try {
                $sender->send('https://hooks.example/hook', self::BODY, WebhookId::fromString('msg_1'));
                self::assertTrue($acknowledged, (string) $status);
            } catch (DeliveryFailed $deliveryFailed) {
                self::assertFalse($acknowledged, (string) $status);
                self::assertSame([$status, 'msg_1', \sprintf('The webhook msg_1 was answered %d.', $status), null, \in_array($status, [408, 429, 500, 503], true)], [$deliveryFailed->status, $deliveryFailed->id->value, $deliveryFailed->getMessage(), $deliveryFailed->getPrevious(), $deliveryFailed->retryable]);
                self::assertNull($deliveryFailed->retryAfter);
                self::assertSame(0, $deliveryFailed->getCode());
                self::assertInstanceOf(WebhookException::class, $deliveryFailed);
            }
        }
    }

    public function testTheWaitAReceiverAsksForIsGivenAndLogged(): void
    {
        $logger = new BufferingLogger();
        $client = new MockHttpClient(new MockResponse('', ['http_code' => 429, 'response_headers' => ['Retry-After' => 'Tue, 03 Nov 2026 12:02:00 GMT']]));

        try {
            new WebhookSender($client, new Signer(), new SigningKeys(HmacSecret::generate()), $this->clock(new DateTimeImmutable('2026-11-03 12:00 UTC')), allowPrivateNetworks: true, logger: $logger)->send('https://hooks.example/hook?token=s3cr3t', self::BODY, WebhookId::fromString('msg_1'));
            self::fail('A 429 was acknowledged.');
        } catch (DeliveryFailed $deliveryFailed) {
            self::assertSame([429, true, 120], [$deliveryFailed->status, $deliveryFailed->retryable, $deliveryFailed->retryAfter]);
        }

        self::assertSame([['notice', 'The webhook {id} was answered {status}: its receiver asks to retry after {retry_after} seconds.', ['id' => 'msg_1', 'status' => 429, 'retry_after' => 120]]], $logger->cleanLogs());
    }

    public function testEachReceiverIsSentToWithItsOwnKeys(): void
    {
        $sent = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$sent): MockResponse {
            $sent[] = $options;

            return new MockResponse('', ['http_code' => 204]);
        });
        $source = new class implements SigningKeySource {
            public function signingKeys(): SigningKeys
            {
                throw new RuntimeException('The store of the common keys is down.');
            }
        };
        $now = new DateTimeImmutable('2026-11-03 12:00');
        $sender = new WebhookSender($client, new Signer(), $source, $this->clock($now), allowPrivateNetworks: true);
        $shop = HmacSecret::generate();
        $partner = HmacSecret::generate();

        $sender->send('https://shop.example/hook', self::BODY, keys: new SigningKeys($shop));
        $sender->send('https://partner.example/hook', self::BODY, keys: new SigningKeys($partner));

        $receive = function (HmacSecret $key, int $delivery) use (&$sent, $now): string {
            $headers = $this->headers($sent[$delivery]['headers']);

            return new WebhookReceiver(new FixedKeys($key), Tolerance::ofSeconds(60))->receive(WebhookHeaders::fromStrings($headers['webhook-id'], $headers['webhook-timestamp'], $headers['webhook-signature']), self::BODY, $now)->rawBody;
        };
        self::assertSame([self::BODY, self::BODY], [$receive($shop, 0), $receive($partner, 1)]);

        $this->expectException(WebhookRejected::class);
        $receive($shop, 1);
    }

    public function testKeysGivenEmptyDoNotFallBackOnTheCommonOnes(): void
    {
        $sender = new WebhookSender(new MockHttpClient(static fn (): MockResponse => self::fail('An unsigned delivery was sent.')), new Signer(), new SigningKeys(HmacSecret::generate()), new NativeClock(), allowPrivateNetworks: true);

        $this->expectException(LogicException::class);
        $sender->send('https://hooks.example/hook', self::BODY, keys: new SigningKeys());
    }

    /**
     * @return iterable<string, array{string, list<int>, bool}>
     */
    public static function ports(): iterable
    {
        yield 'the default port of https' => ['https://hooks.example/hook', [80, 443], true];
        yield 'the default port of https, written' => ['https://hooks.example:443/hook', [443], true];
        yield 'the default port of http' => ['http://hooks.example/hook', [80], true];
        yield 'the default port of http, not listed' => ['http://hooks.example/hook', [443], false];
        yield 'the default port of https, not listed' => ['https://hooks.example/hook', [80], false];
        yield 'another port' => ['https://hooks.example:8443/hook', [80, 443], false];
        yield 'the port of SSH' => ['https://hooks.example:22/hook', [80, 443], false];
        yield 'the port of Redis' => ['https://hooks.example:6379/hook', [80, 443], false];
        yield 'another port, listed' => ['https://hooks.example:8443/hook', [443, 8443], true];
        yield 'localhost keeps any port' => ['http://localhost:8000/hook', [443], true];
        yield 'a name under localhost keeps any port' => ['http://app.localhost:8000/hook', [443], true];
    }

    /**
     * @param list<int> $allowedPorts
     */
    #[DataProvider('ports')]
    public function testADeliveryGoesToAnAllowedPortOnly(string $url, array $allowedPorts, bool $sent): void
    {
        $client = new MockHttpClient(new MockResponse('', ['http_code' => 204]));
        $sender = new WebhookSender($client, new Signer(), new SigningKeys(HmacSecret::generate()), new NativeClock(), allowPrivateNetworks: true, allowPlainHttp: true, allowLocalhost: true, allowedPorts: $allowedPorts);
        $failure = null;

        try {
            $sender->send($url, self::BODY, WebhookId::fromString('msg_1'));
        } catch (DeliveryFailed $deliveryFailed) {
            $failure = [$deliveryFailed->getMessage(), $deliveryFailed->retryable];
        }

        self::assertSame($sent ? null : ["The webhook msg_1 was not sent: the receiver's URL names a port that is not allowed.", false], $failure);
        self::assertSame($sent ? 1 : 0, $client->getRequestsCount());
    }

    public function testByDefaultADeliveryGoesToPorts80And443Only(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse('', ['http_code' => 204]));
        $sender = new WebhookSender($client, new Signer(), new SigningKeys(HmacSecret::generate()), new NativeClock(), allowPrivateNetworks: true, allowPlainHttp: true);
        $sender->send('https://hooks.example/hook', self::BODY);
        $sender->send('http://hooks.example/hook', self::BODY);
        self::assertSame(2, $client->getRequestsCount());

        $this->expectException(DeliveryFailed::class);
        $sender->send('https://hooks.example:8443/hook', self::BODY);
    }

    public function testARedirectIsNotFollowed(): void
    {
        /** @var ArrayObject<int, string> $sent */
        $sent = new ArrayObject();
        $client = new MockHttpClient(static function (string $method, string $url) use ($sent): MockResponse {
            $sent->append($url);

            return 1 === \count($sent)
                ? new MockResponse('', ['http_code' => 302, 'redirect_url' => 'https://93.184.215.15/elsewhere'])
                : new MockResponse('', ['http_code' => 204]);
        });

        try {
            new WebhookSender($client, new Signer(), new SigningKeys(HmacSecret::generate()), new NativeClock(), allowPrivateNetworks: true)->send('https://hooks.example/hook', self::BODY, WebhookId::fromString('msg_1'));
            self::fail('A redirect was followed.');
        } catch (DeliveryFailed $deliveryFailed) {
            self::assertSame(302, $deliveryFailed->status);
        }

        self::assertSame(['https://hooks.example/hook'], $sent->getArrayCopy());
    }

    public function testNoAnswerIsAFailure(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => throw new TransportException('Connection refused'));

        try {
            new WebhookSender($client, new Signer(), new SigningKeys(HmacSecret::generate()), new NativeClock(), allowPrivateNetworks: true)->send('https://hooks.example/hook', self::BODY, WebhookId::fromString('msg_1'));
            self::fail('An unanswered delivery succeeded.');
        } catch (DeliveryFailed $deliveryFailed) {
            self::assertSame([null, 'The webhook msg_1 was not answered: Connection refused', 0, true], [$deliveryFailed->status, $deliveryFailed->getMessage(), $deliveryFailed->getCode(), $deliveryFailed->retryable]);
            self::assertSame(TransportException::class, $deliveryFailed->cause);
            self::assertNull($deliveryFailed->getPrevious());
        }
    }

    public function testAStoreOfSigningKeysThatFailsIsARetryableFailure(): void
    {
        $sent = new ArrayObject();
        $client = new MockHttpClient(static function (string $method, string $url) use ($sent): MockResponse {
            $sent->append($url);

            return new MockResponse('', ['http_code' => 204]);
        });
        $store = new class implements SigningKeySource {
            public function signingKeys(): SigningKeys
            {
                throw new RuntimeException('The vault https://vault.internal/v1/keys?token=s3cr3t did not answer.');
            }
        };

        try {
            new WebhookSender($client, new Signer(), $store, new NativeClock(), allowPrivateNetworks: true)->send('https://hooks.example/hook', self::BODY, WebhookId::fromString('msg_1'));
            self::fail('A delivery without its keys succeeded.');
        } catch (DeliveryFailed $deliveryFailed) {
            self::assertSame([null, 'The webhook msg_1 was not sent: its signing keys could not be read.', true, 'msg_1'], [$deliveryFailed->status, $deliveryFailed->getMessage(), $deliveryFailed->retryable, $deliveryFailed->id->value]);
            self::assertSame(RuntimeException::class, $deliveryFailed->cause);
            self::assertNull($deliveryFailed->getPrevious(), "The store's message, which may carry its credentials, stays out of the chain.");
        }

        self::assertSame([], $sent->getArrayCopy(), 'Nothing unsigned is sent.');
    }

    public function testATransportErrorKeepsOnlyTheOriginOfTheReceiversUrl(): void
    {
        $client = new MockHttpClient(static fn (string $method, string $url): MockResponse => throw new TransportException(\sprintf("Timeout was reached for \"%s\".\nRetry https://user:pass@hooks.example:8443/x?y#z later", $url)));

        try {
            new WebhookSender($client, new Signer(), new SigningKeys(HmacSecret::generate()), new NativeClock(), allowPrivateNetworks: true)->send('https://hooks.example/catch/123/s3cr3t-path?token=s3cr3t-query', self::BODY, WebhookId::fromString('msg_1'));
            self::fail('An unanswered delivery succeeded.');
        } catch (DeliveryFailed $deliveryFailed) {
            self::assertSame('The webhook msg_1 was not answered: Timeout was reached for "https://hooks.example/…". Retry https://hooks.example:8443/… later', $deliveryFailed->getMessage());
            self::assertNull($deliveryFailed->getPrevious());
            self::assertSame(TransportException::class, $deliveryFailed->cause);
        }
    }

    public function testATransportErrorIsBounded(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => throw new TransportException(str_repeat('e', 3000)));

        try {
            new WebhookSender($client, new Signer(), new SigningKeys(HmacSecret::generate()), new NativeClock(), allowPrivateNetworks: true)->send('https://hooks.example/hook', self::BODY, WebhookId::fromString('msg_1'));
            self::fail('An unanswered delivery succeeded.');
        } catch (DeliveryFailed $deliveryFailed) {
            self::assertSame('The webhook msg_1 was not answered: '.str_repeat('e', 500), $deliveryFailed->getMessage());
        }
    }

    public function testATransportErrorIsReadOnlyUpToItsFirst2048Bytes(): void
    {
        // A run of control characters becomes one space: the answer shows where the read stopped.
        $client = new MockHttpClient(static fn (): MockResponse => throw new TransportException('Z'.str_repeat("\n", 2046).'ABC'));

        try {
            new WebhookSender($client, new Signer(), new SigningKeys(HmacSecret::generate()), new NativeClock(), allowPrivateNetworks: true)->send('https://hooks.example/hook', self::BODY, WebhookId::fromString('msg_1'));
            self::fail('An unanswered delivery succeeded.');
        } catch (DeliveryFailed $deliveryFailed) {
            self::assertSame('The webhook msg_1 was not answered: Z A', $deliveryFailed->getMessage());
        }
    }

    public function testABoundedTransportErrorKeepsItsFirstCharacters(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => throw new TransportException('b'.str_repeat('a', 600)));

        try {
            new WebhookSender($client, new Signer(), new SigningKeys(HmacSecret::generate()), new NativeClock(), allowPrivateNetworks: true)->send('https://hooks.example/hook', self::BODY, WebhookId::fromString('msg_1'));
            self::fail('An unanswered delivery succeeded.');
        } catch (DeliveryFailed $deliveryFailed) {
            self::assertSame('The webhook msg_1 was not answered: b'.str_repeat('a', 499), $deliveryFailed->getMessage());
        }
    }

    public function testABoundedTransportErrorIsCutBetweenTwoCharacters(): void
    {
        // `/…` would take bytes 499 to 501: its three bytes are left out together.
        $client = new MockHttpClient(static fn (): MockResponse => throw new TransportException(str_repeat('e', 476).' https://hooks.example/s3cr3t'));

        try {
            new WebhookSender($client, new Signer(), new SigningKeys(HmacSecret::generate()), new NativeClock(), allowPrivateNetworks: true)->send('https://hooks.example/hook', self::BODY, WebhookId::fromString('msg_1'));
            self::fail('An unanswered delivery succeeded.');
        } catch (DeliveryFailed $deliveryFailed) {
            self::assertSame('The webhook msg_1 was not answered: '.str_repeat('e', 476).' https://hooks.example/', $deliveryFailed->getMessage());
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function privateAddresses(): iterable
    {
        yield 'cloud metadata' => ['169.254.169.254'];
        yield 'loopback' => ['127.0.0.1'];
        yield 'IPv6 loopback' => ['::1'];
        yield 'private network' => ['10.0.0.7'];
        yield 'private network in an IPv4-mapped IPv6 address' => ['::ffff:10.0.0.7'];
        yield 'private network in a 6to4 IPv6 address' => ['2002:a00:7::1'];
        yield 'private network in a Teredo IPv6 address' => ['2001:0:4136:e378:8000:63bf:f5ff:fff8'];
        yield 'private network in a NAT64 IPv6 address' => ['64:ff9b::a00:7'];
    }

    #[DataProvider('privateAddresses')]
    public function testAHostThatResolvesToAPrivateAddressIsNotSentTo(string $ip): void
    {
        /** @var ArrayObject<int, string> $sent */
        $sent = new ArrayObject();
        // The guard checks the address the host resolves to before the client connects, and the one it connected to.
        $client = new MockHttpClient(static function (string $method, string $url) use ($sent, $ip): MockResponse {
            $sent->append($url);

            return new MockResponse('', ['http_code' => 204, 'primary_ip' => $ip]);
        })->withOptions(['resolve' => ['hooks.example' => $ip]]);

        try {
            new WebhookSender($client, new Signer(), new SigningKeys(HmacSecret::generate()), new NativeClock())->send('https://hooks.example/hook', self::BODY, WebhookId::fromString('msg_1'));
            self::fail($ip.' was sent to.');
        } catch (DeliveryFailed $deliveryFailed) {
            self::assertNull($deliveryFailed->status);
            self::assertStringContainsString('is blocked for', $deliveryFailed->getMessage());
        }

        self::assertSame('msg_1', new WebhookSender($client, new Signer(), new SigningKeys(HmacSecret::generate()), new NativeClock(), allowPrivateNetworks: true)->send('https://hooks.example/hook', self::BODY, WebhookId::fromString('msg_1'))->value, 'Allowed by the configuration, a private address is sent to.');
    }

    public function testOnlyAnHttpsUrlIsSentToUnlessPlainHttpIsAllowed(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse('', ['http_code' => 204]));
        $strict = new WebhookSender($client, new Signer(), new SigningKeys(HmacSecret::generate()), new NativeClock(), allowPrivateNetworks: true);
        $lenient = new WebhookSender($client, new Signer(), new SigningKeys(HmacSecret::generate()), new NativeClock(), allowPrivateNetworks: true, allowPlainHttp: true);

        foreach ([[$strict, 'http://hooks.example/hook', 'is not an https URL to a host name'], [$strict, 'ftp://hooks.example/hook', 'is not an https URL to a host name'], [$strict, '/hook', 'is not an https URL to a host name'], [$lenient, 'gopher://hooks.example/hook', 'is not an http or https URL to a host name'], [$lenient, 'file:///etc/passwd', 'is not an http or https URL to a host name']] as [$sender, $url, $reason]) {
            try {
                $sender->send($url, self::BODY, WebhookId::fromString('msg_1'));
                self::fail($url.' was sent to.');
            } catch (DeliveryFailed $deliveryFailed) {
                self::assertSame([null, false, \sprintf("The webhook msg_1 was not sent: the receiver's URL %s.", $reason)], [$deliveryFailed->status, $deliveryFailed->retryable, $deliveryFailed->getMessage()]);
            }
        }

        self::assertSame('msg_2', $lenient->send('HTTP://hooks.example/hook', self::BODY, WebhookId::fromString('msg_2'))->value);
        self::assertSame('msg_3', $strict->send('HTTPS://hooks.example/hook', self::BODY, WebhookId::fromString('msg_3'))->value);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unreadableAddresses(): iterable
    {
        // parse_url() read the scheme only: each of these went on to the HTTP client, and, with private networks
        // allowed, to its host.
        yield 'a user and a password' => ['https://user:secret@hooks.example/hook'];
        yield 'credentials before the host' => ['https://hooks.example@evil.example/hook'];
        yield 'an IP address' => ['https://127.0.0.1/hook'];
        yield 'an IP address in decimal' => ['https://2130706433/hook'];
        yield 'an IPv6 address' => ['https://[::1]/hook'];
        yield 'a host of one name' => ['https://metadata/computeMetadata/v1/'];
        yield 'port 0' => ['https://hooks.example:0/hook'];
        yield 'no host' => ['https:///hook'];
    }

    #[DataProvider('unreadableAddresses')]
    public function testAnAddressThatIsNotAHostNameIsNeverSentTo(string $url): void
    {
        $sent = new ArrayObject();
        $client = new MockHttpClient(static function (string $method, string $url) use ($sent): MockResponse {
            $sent->append($url);

            return new MockResponse('', ['http_code' => 204]);
        });

        foreach ([false, true] as $plainHttp) {
            try {
                new WebhookSender($client, new Signer(), new SigningKeys(HmacSecret::generate()), new NativeClock(), allowPrivateNetworks: true, allowPlainHttp: $plainHttp)->send($url, self::BODY, WebhookId::fromString('msg_1'));
                self::fail($url.' was sent to.');
            } catch (DeliveryFailed $deliveryFailed) {
                self::assertSame([null, false], [$deliveryFailed->status, $deliveryFailed->retryable]);
                self::assertStringContainsString('to a host name', $deliveryFailed->getMessage());
            }
        }

        self::assertCount(0, $sent);
    }

    public function testAReceiverOnLocalhostIsSentToOnlyWhenAllowed(): void
    {
        $sent = new ArrayObject();
        $client = new MockHttpClient(static function (string $method, string $url) use ($sent): MockResponse {
            $sent->append($url);

            return new MockResponse('', ['http_code' => 204]);
        });
        $sender = static fn (bool $allowLocalhost, bool $allowPrivateNetworks = true): WebhookSender => new WebhookSender($client, new Signer(), new SigningKeys(HmacSecret::generate()), new NativeClock(), allowPrivateNetworks: $allowPrivateNetworks, allowPlainHttp: true, allowLocalhost: $allowLocalhost);

        foreach (['http://localhost:8000/hook', 'http://app.localhost/hook'] as $url) {
            try {
                $sender(false)->send($url, self::BODY, WebhookId::fromString('msg_1'));
                self::fail($url.' was sent to.');
            } catch (DeliveryFailed $deliveryFailed) {
                self::assertStringContainsString('to a host name', $deliveryFailed->getMessage());
            }

            $sender(true)->send($url, self::BODY, WebhookId::fromString('msg_1'));
        }

        foreach (['http://127.0.0.1/hook', 'http://localhostx/hook', 'http://intranet/hook'] as $url) {
            try {
                $sender(true)->send($url, self::BODY, WebhookId::fromString('msg_1'));
                self::fail($url.' was sent to.');
            } catch (DeliveryFailed $deliveryFailed) {
                self::assertStringContainsString('to a host name', $deliveryFailed->getMessage());
            }
        }

        self::assertSame(['http://localhost:8000/hook', 'http://app.localhost/hook'], $sent->getArrayCopy());

        try {
            new WebhookSender($client, new Signer(), new SigningKeys(HmacSecret::generate()), new NativeClock(), allowPrivateNetworks: true, allowPlainHttp: true)->send('http://localhost:8000/hook', self::BODY, WebhookId::fromString('msg_1'));
            self::fail('localhost was sent to by default.');
        } catch (DeliveryFailed $deliveryFailed) {
            self::assertStringContainsString('to a host name', $deliveryFailed->getMessage());
        }

        // localhost resolves to the loopback address: the guard still stops it unless private networks are allowed.
        try {
            $sender(true, false)->send('http://localhost:8000/hook', self::BODY, WebhookId::fromString('msg_1'));
            self::fail('localhost was sent to past the guard.');
        } catch (DeliveryFailed $deliveryFailed) {
            self::assertStringContainsString('is blocked for', $deliveryFailed->getMessage());
        }

        self::assertCount(2, $sent);
    }

    public function testTheAddressIsSentInItsCanonicalForm(): void
    {
        $sent = new ArrayObject();
        $client = new MockHttpClient(static function (string $method, string $url) use ($sent): MockResponse {
            $sent->append($url);

            return new MockResponse('', ['http_code' => 204]);
        });

        new WebhookSender($client, new Signer(), new SigningKeys(HmacSecret::generate()), new NativeClock(), allowPrivateNetworks: true)->send('HTTPS://Hooks.Bücher.Example.:443/a/%2e%2e/hook', self::BODY);

        self::assertSame(['https://hooks.xn--bcher-kva.example/hook'], $sent->getArrayCopy());
    }

    public function testWithoutAClientNothingIsSent(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('Sending webhooks needs an HTTP client: enable framework.http_client.');

        new WebhookSender(null, new Signer(), new SigningKeys(HmacSecret::generate()), new NativeClock())->send('https://hooks.example/hook', self::BODY);
    }

    /**
     * @param mixed $lines the request's normalized header lines
     *
     * @return array<string, string>
     */
    private function headers(mixed $lines): array
    {
        self::assertIsArray($lines);
        $headers = [];

        foreach ($lines as $line) {
            self::assertIsString($line);
            [$name, $value] = explode(': ', $line, 2);
            $headers[strtolower($name)] = $value;
        }

        return $headers;
    }

    private function clock(DateTimeImmutable $now): ClockInterface
    {
        return new readonly class($now) implements ClockInterface {
            public function __construct(
                private DateTimeImmutable $now,
            ) {
            }

            public function now(): DateTimeImmutable
            {
                return $this->now;
            }
        };
    }
}
