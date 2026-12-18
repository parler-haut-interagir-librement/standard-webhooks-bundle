<?php

declare(strict_types=1);

namespace Phil\StandardWebhooksBundle\Application;

use RuntimeException;

/**
 * Where the keys this application signs deliveries with come from: the configuration, or a remote store of the
 * application's own — a secrets manager, a KMS, a vault — whose keys rotate without a deployment.
 *
 * It is asked before each signature; with `signing_key_source` or `signing_key_secret`, the bundle keeps what it
 * returns in memory for `signing_key_lifetime` seconds, so that the store is not called once per delivery.
 */
interface SigningKeySource
{
    /**
     * @throws RuntimeException when the store cannot give the keys: with `signing_key_source`, the last keys it gave
     *                          sign for `signing_key_grace` seconds more; past them, the delivery is not sent, and
     *                          fails with a retryable `DeliveryFailed`
     */
    public function signingKeys(): SigningKeys;
}
