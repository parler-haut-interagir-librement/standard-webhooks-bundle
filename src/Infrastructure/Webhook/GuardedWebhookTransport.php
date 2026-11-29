<?php

declare(strict_types=1);

namespace Phil\StandardWebhooksBundle\Infrastructure\Webhook;

use Phil\StandardWebhooks\WebhookId;
use Phil\StandardWebhooksBundle\Infrastructure\Http\DeliveryFailed;
use Phil\Url\Exception\InvalidUrl;
use Phil\Url\Url;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Webhook\Server\TransportInterface;
use Symfony\Component\Webhook\Subscriber;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * The decorator of the Webhook component's `webhook.transport` that sends where `WebhookSender` sends, and fails as it
 * fails. The subscriber's URL is read by phil/url, as a browser reads it, and handed on in its canonical form; one
 * that is not `https` (or `http` with `$allowPlainHttp`), that has a user name or a password, or whose host is an IP
 * address, a single name, or `localhost` without `$allowLocalhost`, is refused before any request.
 *
 * A failure is a `DeliveryFailed` for the event's id: an answer outside `2xx`, which the component's transport leaves
 * to the HTTP client, gives its status; no answer gives the transport error with each URL cut to its origin, so that
 * a receiver's secret in its path or its query reaches neither a log nor a failed Messenger message.
 */
final readonly class GuardedWebhookTransport implements TransportInterface
{
    public function __construct(
        private TransportInterface $transport,
        private bool $allowPlainHttp = false,
        private bool $allowLocalhost = false,
    ) {
    }

    /**
     * @throws DeliveryFailed when the URL is refused, or the receiver does not answer `2xx`
     */
    public function send(Subscriber $subscriber, RemoteEvent $event): void
    {
        $id = WebhookId::fromString($event->getId());
        $address = $this->address($subscriber->getUrl());

        if (!$address instanceof Url || ('https' !== $address->scheme && !$this->allowPlainHttp)) {
            throw DeliveryFailed::refused($id, $this->allowPlainHttp ? "the receiver's URL is not an http or https URL to a host name" : "the receiver's URL is not an https URL to a host name");
        }

        try {
            $this->transport->send(new Subscriber($address->toString(), $subscriber->getSecret()), $event);
        } catch (HttpExceptionInterface $httpException) {
            throw DeliveryFailed::answered($id, $httpException->getResponse()->getStatusCode());
        } catch (TransportExceptionInterface $transportException) {
            throw DeliveryFailed::unanswered($id, $transportException);
        }
    }

    private function address(string $url): ?Url
    {
        try {
            return Url::fromString($url, allowLocalhost: $this->allowLocalhost);
        } catch (InvalidUrl) {
            return null;
        }
    }
}
