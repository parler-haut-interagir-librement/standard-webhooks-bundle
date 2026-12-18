<?php

declare(strict_types=1);

namespace Phil\StandardWebhooksBundle\Infrastructure\Keys;

use Phil\SecretsRotationBundle\Application\KeyRings;
use Phil\StandardWebhooks\HmacSecret;
use Phil\StandardWebhooksBundle\Application\SigningKeys;
use Phil\StandardWebhooksBundle\Application\SigningKeySource;
use RuntimeException;

/**
 * The signing keys of a secret rotated by `phil/secrets-rotation-bundle`, `signing_key_ring`: each material of its
 * ring is a `v1` HMAC secret, the current one first, the staged and previous ones signing beside it so that a receiver
 * that knows only one of them keeps accepting. The ring is read through `KeyRings`, which reads the store at each call:
 * a rotation reaches a running worker within one `signing_key_lifetime`.
 *
 * A material is used as the secret's bytes, as `whsec_` carries them in base64: the secret's generator gives 24 to 64
 * of them, the 32 random bytes of the default.
 */
final readonly class KeyRingSigningKeys implements SigningKeySource
{
    public function __construct(
        private KeyRings $keyRings,
        private string $secret,
    ) {
    }

    /**
     * @throws RuntimeException when the ring cannot be read, or is not initialized yet
     */
    public function signingKeys(): SigningKeys
    {
        $keys = [];

        foreach ($this->keyRings->materials($this->secret) as $material) {
            $keys[] = HmacSecret::fromString(HmacSecret::PREFIX.sodium_bin2base64($material, \SODIUM_BASE64_VARIANT_ORIGINAL));
        }

        return new SigningKeys(...$keys);
    }
}
