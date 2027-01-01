<?php

declare(strict_types=1);

namespace Phil\StandardWebhooksBundle\Infrastructure\Webhook;

use LogicException;
use Phil\StandardWebhooks\Signer;
use Phil\StandardWebhooks\WebhookId;
use Phil\StandardWebhooks\WebhookTimestamp;
use Phil\StandardWebhooksBundle\Application\SigningKeySource;
use Phil\StandardWebhooksBundle\Infrastructure\Http\DeliveryFailed;
use Psr\Clock\ClockInterface;
use RuntimeException;
use SensitiveParameter;
use Symfony\Component\HttpClient\HttpOptions;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Webhook\Server\RequestConfiguratorInterface;

/**
 * The signer of the Webhook component's `webhook.transport`, in place of its `webhook.signer`: the body the component
 * serialized, signed per Standard Webhooks with the keys of the signing key source, as `WebhookSender` signs it. The
 * event's id is the `webhook-id`, the same on every attempt of one event; the timestamp is the clock's; the three
 * signature headers replace any header of the same name, whatever its case. The request follows no redirect and
 * lasts `$timeout` seconds at most, whatever the pace of the receiver.
 *
 * A subscriber's own secret is never a key: it would travel, serialized, with each `SendWebhookMessage` a Messenger
 * transport queues. Every subscriber is given {@see self::SUBSCRIBER_SECRET} instead, and any other secret is refused
 * with a message that does not repeat it.
 */
final readonly class StandardWebhooksRequestSigner implements RequestConfiguratorInterface
{
    /**
     * The secret of every `Subscriber` of `webhook.transport`: a name, not a key, which says that the deliveries are
     * signed with `phil_standard_webhooks.signing_keys`.
     */
    public const string SUBSCRIBER_SECRET = 'phil_standard_webhooks.signing_keys';

    /**
     * The headers the signature owns, in lower case.
     */
    private const array SIGNATURE_HEADERS = ['webhook-id', 'webhook-timestamp', 'webhook-signature'];

    public function __construct(
        private Signer $signer,
        private SigningKeySource $keys,
        private ClockInterface $clock,
        private float $timeout = 10.0,
    ) {
    }

    public function configure(RemoteEvent $event, #[SensitiveParameter] string $secret, HttpOptions $options): void
    {
        if (!hash_equals(self::SUBSCRIBER_SECRET, $secret)) {
            throw new LogicException(\sprintf('A subscriber of webhook.transport is given the secret "%s", not a key of its own: the deliveries are signed with phil_standard_webhooks.signing_keys, and a key in the subscriber would travel with each SendWebhookMessage.', self::SUBSCRIBER_SECRET));
        }

        $current = $options->toArray();
        $body = $current['body'] ?? null;

        if (!\is_string($body)) {
            throw new LogicException('The body of a webhook must be serialized to a string before it is signed: keep the body configurator of webhook.transport.');
        }

        $id = WebhookId::fromString($event->getId());

        try {
            $keys = $this->keys->signingKeys();
        } catch (RuntimeException $runtimeException) {
            throw DeliveryFailed::unsigned($id, $runtimeException);
        }

        [$key, $others] = $keys->split();
        $signed = $this->signer->sign($id, WebhookTimestamp::fromDateTime($this->clock->now()), $body, $key, ...$others);

        $options
            ->setHeaders([...$this->unsigned($current['headers'] ?? []), ...$signed->toArray()])
            ->setMaxRedirects(0)
            ->setTimeout($this->timeout)
            ->setMaxDuration($this->timeout);
    }

    /**
     * The headers set before, without those the signature owns: a name to a value, or a `Name: value` line.
     *
     * @return array<array-key, mixed>
     */
    private function unsigned(mixed $headers): array
    {
        if (!is_iterable($headers)) {
            return [];
        }

        $kept = [];

        foreach ($headers as $name => $value) {
            $header = \is_string($name) ? $name : (\is_string($value) ? strstr($value, ':', true) : false);

            if (\is_string($header) && \in_array(strtolower(trim($header)), self::SIGNATURE_HEADERS, true)) {
                continue;
            }

            if (\is_string($name)) {
                $kept[$name] = $value;
            } else {
                $kept[] = $value;
            }
        }

        return $kept;
    }
}
