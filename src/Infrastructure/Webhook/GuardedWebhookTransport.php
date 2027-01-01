<?php

declare(strict_types=1);

namespace Phil\StandardWebhooksBundle\Infrastructure\Webhook;

use Phil\StandardWebhooks\WebhookId;
use Phil\StandardWebhooksBundle\Infrastructure\Http\DeliveryFailed;
use Phil\StandardWebhooksBundle\Infrastructure\Http\ReceiverAddress;
use Phil\StandardWebhooksBundle\Infrastructure\Http\UnacknowledgedAnswer;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Webhook\Server\TransportInterface;
use Symfony\Component\Webhook\Subscriber;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * The decorator of the Webhook component's `webhook.transport` that sends where `WebhookSender` sends, and fails as it
 * fails. The subscriber's URL is read by phil/url, as a browser reads it, and handed on in its canonical form; one
 * that is not `https` (or `http` with `$allowPlainHttp`), that has a user name or a password, or whose host is an IP
 * address, a single name, or `localhost` without `$allowLocalhost`, or that names a port outside `$allowedPorts`, is refused before any request.
 *
 * A failure is a `DeliveryFailed` for the event's id: an answer outside `2xx`, which the component's transport leaves
 * to the HTTP client, gives its status and its `Retry-After`, which is logged; no answer gives the transport error with
 * each URL cut to its origin, so that the failure never repeats a receiver's secret in its path or its query. The log of
 * the HTTP client and the queued `SendWebhookMessage` hold the whole URL all the same: see `doc/sending.md`.
 */
final readonly class GuardedWebhookTransport implements TransportInterface
{
    private ReceiverAddress $receivers;

    private UnacknowledgedAnswer $unacknowledged;

    /**
     * @param ClockInterface|null $clock        counts the seconds to the date of a `Retry-After`; without it, only a
     *                                          number of seconds is read
     * @param list<int>           $allowedPorts the ports of a receiver; `localhost`, when allowed, keeps any port
     */
    public function __construct(
        private TransportInterface $transport,
        bool $allowPlainHttp = false,
        bool $allowLocalhost = false,
        ?ClockInterface $clock = null,
        ?LoggerInterface $logger = null,
        array $allowedPorts = ReceiverAddress::DEFAULT_PORTS,
    ) {
        $this->receivers = new ReceiverAddress($allowPlainHttp, $allowLocalhost, $allowedPorts);
        $this->unacknowledged = new UnacknowledgedAnswer($clock, $logger);
    }

    /**
     * @throws DeliveryFailed when the URL is refused, or the receiver does not answer `2xx`
     */
    public function send(Subscriber $subscriber, RemoteEvent $event): void
    {
        $id = WebhookId::fromString($event->getId());
        $address = $this->receivers->of($id, $subscriber->getUrl());

        try {
            $this->transport->send(new Subscriber($address->toString(), $subscriber->getSecret()), $event);
        } catch (HttpExceptionInterface $httpException) {
            throw $this->unacknowledged->failure($id, $httpException->getResponse());
        } catch (TransportExceptionInterface $transportException) {
            throw DeliveryFailed::unanswered($id, $transportException);
        }
    }
}
