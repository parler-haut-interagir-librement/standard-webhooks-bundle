<?php

declare(strict_types=1);

namespace Phil\StandardWebhooksBundle\Infrastructure\Http;

use Phil\StandardWebhooks\WebhookId;
use Phil\Url\Exception\InvalidUrl;
use Phil\Url\Url;

/**
 * Reads the URL of a receiver, usually given by a third party, and refuses one a delivery must not go to.
 *
 * @internal
 */
final readonly class ReceiverAddress
{
    public const array DEFAULT_PORTS = [80, 443];

    /**
     * @param list<int> $allowedPorts the ports of a receiver; `localhost`, when allowed, keeps any port
     */
    public function __construct(
        private bool $allowPlainHttp,
        private bool $allowLocalhost,
        private array $allowedPorts,
    ) {
    }

    /**
     * @throws DeliveryFailed when the address is refused
     */
    public function of(WebhookId $id, string $url): Url
    {
        try {
            $address = Url::fromString($url, allowLocalhost: $this->allowLocalhost);
        } catch (InvalidUrl) {
            $address = null;
        }

        if (!$address instanceof Url || ('https' !== $address->scheme && !$this->allowPlainHttp)) {
            throw DeliveryFailed::refused($id, $this->allowPlainHttp ? "the receiver's URL is not an http or https URL to a host name" : "the receiver's URL is not an https URL to a host name");
        }

        // phil/url leaves out the default port of the scheme.
        $port = $address->port ?? ('https' === $address->scheme ? 443 : 80);

        if (!\in_array($port, $this->allowedPorts, true) && !$this->isLocal($address)) {
            throw DeliveryFailed::refused($id, "the receiver's URL names a port that is not allowed");
        }

        return $address;
    }

    /**
     * Such a host is read only with `allow_localhost`.
     */
    private function isLocal(Url $address): bool
    {
        return 'localhost' === $address->host || str_ends_with($address->host, '.localhost');
    }
}
