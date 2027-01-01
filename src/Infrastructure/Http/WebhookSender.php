<?php

declare(strict_types=1);

namespace Phil\StandardWebhooksBundle\Infrastructure\Http;

use LogicException;
use Phil\StandardWebhooks\Signer;
use Phil\StandardWebhooks\WebhookId;
use Phil\StandardWebhooks\WebhookTimestamp;
use Phil\StandardWebhooksBundle\Application\SigningKeys;
use Phil\StandardWebhooksBundle\Application\SigningKeySource;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * One attempt of a delivery, of `$timeout` seconds at most from the connection to the answer, whatever the pace of the
 * receiver: the body signed at the current time with the receiver's own keys, or those of the signing
 * key source, sent as a JSON `POST` that follows no redirect. A new delivery gets a new id; **a retry passes the id of the first attempt**, so that
 * the receiver's deduplication absorbs it. The retry schedule is the application's; the wait a receiver asks for with
 * `Retry-After` is logged, and given by `DeliveryFailed::$retryAfter`.
 *
 * A receiver's URL is usually given by a third party, so the sender guards against server-side request forgery:
 * only an `https` URL is sent to, unless `$allowPlainHttp`; the URL is read by phil/url, as a browser reads it, and
 * sent in its canonical form, so that one with a user name or a password, or whose host is an IP address — written
 * dotted, as a single number, or in IPv6 — or a single name, `https://metadata/`, is refused before any request,
 * whatever the configuration — `localhost` and the names under `.localhost` too, unless `$allowLocalhost`, for a
 * receiver of the development machine, which then also needs `$allowPrivateNetworks`; a port outside `$allowedPorts` is
 * refused too, so that the URL cannot reach another service of a public host; and, unless `$allowPrivateNetworks`, the client is wrapped in
 * `NoPrivateNetworkHttpClient`, which refuses a host that resolves to a loopback, private, link-local or reserved
 * address — a cloud metadata endpoint, a service of the internal network.
 */
final readonly class WebhookSender
{
    private ?HttpClientInterface $client;

    private ReceiverAddress $receivers;

    private UnacknowledgedAnswer $unacknowledged;

    /**
     * @param list<int> $allowedPorts the ports of a receiver; `localhost`, when allowed, keeps any port
     */
    public function __construct(
        ?HttpClientInterface $client,
        private Signer $signer,
        private SigningKeySource $keys,
        private ClockInterface $clock,
        private float $timeout = 10.0,
        bool $allowPrivateNetworks = false,
        bool $allowPlainHttp = false,
        bool $allowLocalhost = false,
        ?LoggerInterface $logger = null,
        array $allowedPorts = ReceiverAddress::DEFAULT_PORTS,
    ) {
        $this->receivers = new ReceiverAddress($allowPlainHttp, $allowLocalhost, $allowedPorts);
        $this->unacknowledged = new UnacknowledgedAnswer($clock, $logger);
        $this->client = !$client instanceof HttpClientInterface || $allowPrivateNetworks ? $client : $this->guarded($client);
    }

    /**
     * @param array<string, string> $headers more headers
     * @param SigningKeys|null      $keys    the receiver's own keys, in place of those of the signing key source; never
     *                                       put them in a queued message
     *
     * @return WebhookId the id of the delivery, to retry with
     *
     * @throws DeliveryFailed when the receiver does not answer `2xx`, or the store of the signing keys fails
     */
    public function send(string $url, string $body, ?WebhookId $id = null, array $headers = [], ?SigningKeys $keys = null): WebhookId
    {
        if (!$this->client instanceof HttpClientInterface) {
            throw new LogicException('Sending webhooks needs an HTTP client: enable framework.http_client.');
        }

        $id ??= WebhookId::generate();
        $address = $this->receivers->of($id, $url);

        try {
            $signingKeys = ($keys ?? $this->keys)->signingKeys();
        } catch (RuntimeException $runtimeException) {
            throw DeliveryFailed::unsigned($id, $runtimeException);
        }

        [$key, $others] = $signingKeys->split();
        $signed = $this->signer->sign($id, WebhookTimestamp::fromDateTime($this->clock->now()), $body, $key, ...$others);

        try {
            $response = $this->client->request('POST', $address->toString(), [
                'headers' => ['Content-Type' => 'application/json', ...$headers, ...$signed->toArray()],
                'body' => $body,
                'max_redirects' => 0,
                'timeout' => $this->timeout,
                'max_duration' => $this->timeout,
            ]);
            $status = $response->getStatusCode();
        } catch (TransportExceptionInterface $transportException) {
            throw DeliveryFailed::unanswered($id, $transportException);
        }

        if ($status < 200 || $status > 299) {
            throw $this->unacknowledged->failure($id, $response);
        }

        return $id;
    }

    private function guarded(HttpClientInterface $client): HttpClientInterface
    {
        if (!class_exists(NoPrivateNetworkHttpClient::class)) {
            throw new LogicException('Guarding webhook deliveries against private networks needs symfony/http-client; install it, or set phil_standard_webhooks.allow_private_networks.');
        }

        return new NoPrivateNetworkHttpClient($client);
    }
}
