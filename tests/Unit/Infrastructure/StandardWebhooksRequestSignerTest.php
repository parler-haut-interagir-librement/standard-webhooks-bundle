<?php

declare(strict_types=1);

namespace Phil\StandardWebhooksBundle\Tests\Unit\Infrastructure;

use DateTimeImmutable;
use LogicException;
use Phil\StandardWebhooks\Exception\InvalidWebhookValue;
use Phil\StandardWebhooks\FixedKeys;
use Phil\StandardWebhooks\HmacSecret;
use Phil\StandardWebhooks\Signer;
use Phil\StandardWebhooks\Tolerance;
use Phil\StandardWebhooks\WebhookHeaders;
use Phil\StandardWebhooks\WebhookReceiver;
use Phil\StandardWebhooksBundle\Application\SigningKeys;
use Phil\StandardWebhooksBundle\Application\SigningKeySource;
use Phil\StandardWebhooksBundle\Infrastructure\Http\DeliveryFailed;
use Phil\StandardWebhooksBundle\Infrastructure\Webhook\StandardWebhooksRequestSigner;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\HttpOptions;
use Symfony\Component\RemoteEvent\RemoteEvent;

#[CoversClass(StandardWebhooksRequestSigner::class)]
final class StandardWebhooksRequestSignerTest extends TestCase
{
    private const string BODY = '{"timestamp":"2026-10-31T12:00:00Z","data":{},"type":"invoice.paid"}';

    private const string NOW = '2026-11-03 12:00 UTC';

    public function testTheBodyIsSignedWithTheConfiguredKeysAndTheEventsId(): void
    {
        $current = HmacSecret::generate();
        $old = HmacSecret::generate();
        $options = new HttpOptions()->setBody(self::BODY)->setHeaders(['Content-Type' => 'application/json', 'X-Tenant' => 'a']);

        $this->signer(new SigningKeys($current, $old), 2.5)->configure($this->event('msg_1'), StandardWebhooksRequestSigner::SUBSCRIBER_SECRET, $options);

        $sent = $options->toArray();
        self::assertSame([self::BODY, 0, 2.5, 2.5], [$sent['body'], $sent['max_redirects'], $sent['timeout'], $sent['max_duration']]);
        self::assertIsArray($sent['headers']);
        /** @var array<string, string> $headers */
        $headers = $sent['headers'];
        self::assertSame(['Content-Type', 'X-Tenant', 'webhook-id', 'webhook-timestamp', 'webhook-signature'], array_keys($headers));
        self::assertSame(['application/json', 'a', 'msg_1', (string) new DateTimeImmutable(self::NOW)->getTimestamp()], [$headers['Content-Type'], $headers['X-Tenant'], $headers['webhook-id'], $headers['webhook-timestamp']]);
        self::assertSame(2, substr_count($headers['webhook-signature'], 'v1,'));

        foreach ([$current, $old] as $key) {
            $received = new WebhookReceiver(new FixedKeys($key), Tolerance::ofSeconds(60))->receive(WebhookHeaders::fromStrings($headers['webhook-id'], $headers['webhook-timestamp'], $headers['webhook-signature']), self::BODY, new DateTimeImmutable(self::NOW));
            self::assertSame('msg_1', $received->id->value);
        }
    }

    public function testTheTimeoutIsTenSecondsByDefault(): void
    {
        $options = new HttpOptions()->setBody(self::BODY);

        new StandardWebhooksRequestSigner(new Signer(), new SigningKeys(HmacSecret::generate()), new MockClock(self::NOW))->configure($this->event('msg_1'), StandardWebhooksRequestSigner::SUBSCRIBER_SECRET, $options);

        self::assertSame(10.0, $options->toArray()['timeout']);
        self::assertSame(10.0, $options->toArray()['max_duration']);
    }

    /**
     * The component's headers configurator sets `Webhook-Id` and `Webhook-Timestamp`: the signature owns them, in
     * any case, as a name or as a line.
     */
    public function testTheSignatureHeadersReplaceThoseOfTheSameNameInAnyCase(): void
    {
        $options = new HttpOptions()->setBody(self::BODY)->setHeaders([
            'Webhook-Id' => 'evt_forged',
            'WEBHOOK-TIMESTAMP' => '1',
            'webhook-signature' => 'v1,forged',
            'Webhook-Event' => 'invoice.paid',
            'Webhook-Signature: v1,forged-line',
            ' webhook-id : evt_forged-line',
            'X-Line: kept',
            'not a header line',
        ]);

        $this->signer(new SigningKeys(HmacSecret::generate()))->configure($this->event('msg_1'), StandardWebhooksRequestSigner::SUBSCRIBER_SECRET, $options);

        self::assertSame([
            'Webhook-Event' => 'invoice.paid',
            0 => 'X-Line: kept',
            1 => 'not a header line',
            'webhook-id' => 'msg_1',
        ], array_diff_key((array) $options->toArray()['headers'], ['webhook-timestamp' => true, 'webhook-signature' => true]));
    }

    public function testHeadersGivenAsAnIterableAreKept(): void
    {
        $options = new HttpOptions()->setBody(self::BODY)->setHeaders((static function (): iterable {
            yield 'X-Tenant' => 'a';
            yield 'webhook-id' => 'evt_forged';
        })());

        $this->signer(new SigningKeys(HmacSecret::generate()))->configure($this->event('msg_1'), StandardWebhooksRequestSigner::SUBSCRIBER_SECRET, $options);

        /** @var array<string, string> $headers */
        $headers = $options->toArray()['headers'];
        self::assertSame(['a', 'msg_1'], [$headers['X-Tenant'], $headers['webhook-id']]);
    }

    public function testASecretOfItsOwnIsRefusedWithoutBeingRepeated(): void
    {
        foreach (['whsec_a2tra2tra2tra2tra2tra2tra2tra2tra2tra2s=', 'phil_standard_webhooks.signing_key', 'phil_standard_webhooks.signing_keys '] as $secret) {
            $options = new HttpOptions()->setBody(self::BODY);

            try {
                $this->signer(new SigningKeys(HmacSecret::generate()))->configure($this->event('msg_1'), $secret, $options);
                self::fail('A secret of its own was accepted.');
            } catch (LogicException $logicException) {
                self::assertSame('A subscriber of webhook.transport is given the secret "phil_standard_webhooks.signing_keys", not a key of its own: the deliveries are signed with phil_standard_webhooks.signing_keys, and a key in the subscriber would travel with each SendWebhookMessage.', $logicException->getMessage());
                self::assertArrayNotHasKey('headers', $options->toArray());
            }
        }
    }

    public function testABodyThatIsNotAStringIsRefused(): void
    {
        foreach ([new HttpOptions(), new HttpOptions()->setBody(['a' => 'b'])] as $options) {
            try {
                $this->signer(new SigningKeys(HmacSecret::generate()))->configure($this->event('msg_1'), StandardWebhooksRequestSigner::SUBSCRIBER_SECRET, $options);
                self::fail('A body that is not a string was signed.');
            } catch (LogicException $logicException) {
                self::assertSame('The body of a webhook must be serialized to a string before it is signed: keep the body configurator of webhook.transport.', $logicException->getMessage());
            }
        }
    }

    public function testAnEventIdThatIsNoWebhookIdIsRefused(): void
    {
        $this->expectException(InvalidWebhookValue::class);

        $this->signer(new SigningKeys(HmacSecret::generate()))->configure($this->event('evt.1'), StandardWebhooksRequestSigner::SUBSCRIBER_SECRET, new HttpOptions()->setBody(self::BODY));
    }

    public function testNoSigningKeyIsAnError(): void
    {
        $this->expectExceptionObject(new LogicException('No signing key is configured: set phil_standard_webhooks.signing_keys, or have its signing_key_source give one.'));

        $this->signer(new SigningKeys())->configure($this->event('msg_1'), StandardWebhooksRequestSigner::SUBSCRIBER_SECRET, new HttpOptions()->setBody(self::BODY));
    }

    public function testAStoreOfSigningKeysThatFailsIsARetryableFailure(): void
    {
        $store = new class implements SigningKeySource {
            public function signingKeys(): SigningKeys
            {
                throw new RuntimeException('The vault https://vault.internal/v1/keys?token=s3cr3t did not answer.');
            }
        };
        $options = new HttpOptions()->setBody(self::BODY);

        try {
            new StandardWebhooksRequestSigner(new Signer(), $store, new MockClock(self::NOW))->configure($this->event('msg_1'), StandardWebhooksRequestSigner::SUBSCRIBER_SECRET, $options);
            self::fail('A delivery without its keys was signed.');
        } catch (DeliveryFailed $deliveryFailed) {
            self::assertSame(['msg_1', 'The webhook msg_1 was not sent: its signing keys could not be read.', true, RuntimeException::class], [$deliveryFailed->id->value, $deliveryFailed->getMessage(), $deliveryFailed->retryable, $deliveryFailed->cause]);
            self::assertNull($deliveryFailed->getPrevious());
        }

        self::assertArrayNotHasKey('headers', $options->toArray(), 'Nothing is signed.');
    }

    private function signer(SigningKeys $keys, float $timeout = 10.0): StandardWebhooksRequestSigner
    {
        return new StandardWebhooksRequestSigner(new Signer(), $keys, new MockClock(self::NOW), $timeout);
    }

    private function event(string $id): RemoteEvent
    {
        return new RemoteEvent('invoice.paid', $id, ['timestamp' => '2026-10-31T12:00:00Z', 'data' => []]);
    }
}
