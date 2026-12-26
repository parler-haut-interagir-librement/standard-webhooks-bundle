<?php

declare(strict_types=1);

namespace Phil\StandardWebhooksBundle\Infrastructure\Keys;

use Phil\StandardWebhooksBundle\Application\SigningKeys;
use Phil\StandardWebhooksBundle\Application\SigningKeySource;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Secrets\AbstractVault;

/**
 * The signing keys held by one secret of Symfony's vault, `secrets:set`: the keys separated by spaces or line breaks,
 * the current one first. The local vault, `secrets:set --local`, comes before the encrypted one, as it does for the
 * secrets Symfony reads. The secret is decrypted at each call rather than read through `%env()%`, which a container
 * resolves once per process: a long-running worker sees a rotation without a restart.
 */
final readonly class SymfonySecretSigningKeys implements SigningKeySource
{
    public function __construct(
        private AbstractVault $vault,
        private string $name,
        private ?AbstractVault $localVault = null,
    ) {
    }

    /**
     * @throws RuntimeException when the vault cannot reveal the secret, or the secret holds no key
     */
    public function signingKeys(): SigningKeys
    {
        $value = $this->localVault?->reveal($this->name) ?? $this->vault->reveal($this->name);

        if (null === $value) {
            throw new RuntimeException(\sprintf('The signing keys could not be read from the secret "%s": %s', $this->name, $this->vault->getLastMessage() ?? 'the vault revealed nothing.'));
        }

        if (0 === preg_match_all('/\S+/', $value, $keys)) {
            throw new RuntimeException(\sprintf('The secret "%s" holds no signing key.', $this->name));
        }

        return SigningKeys::fromStrings($keys[0]);
    }
}
