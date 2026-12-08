<?php

declare(strict_types=1);

namespace Phil\StandardWebhooksBundle\Tests\Functional\App;

use Phil\StandardWebhooksBundle\Application\SigningKeys;
use Phil\StandardWebhooksBundle\Application\SigningKeySource;
use SensitiveParameter;

/**
 * A remote store of the signing keys, as a vault would be, that holds the HMAC secret the receiver shares. The calls
 * are counted.
 */
final class VaultSigningKeys implements SigningKeySource
{
    public int $calls = 0;

    public function __construct(
        #[SensitiveParameter]
        private readonly string $secret,
    ) {
    }

    public function signingKeys(): SigningKeys
    {
        ++$this->calls;

        return SigningKeys::fromStrings([$this->secret]);
    }
}
