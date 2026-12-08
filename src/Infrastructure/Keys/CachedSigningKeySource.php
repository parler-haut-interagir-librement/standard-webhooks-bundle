<?php

declare(strict_types=1);

namespace Phil\StandardWebhooksBundle\Infrastructure\Keys;

use DateTimeImmutable;
use InvalidArgumentException;
use Phil\StandardWebhooksBundle\Application\SigningKeys;
use Phil\StandardWebhooksBundle\Application\SigningKeySource;
use Psr\Clock\ClockInterface;

/**
 * A remote source of signing keys, asked once per `$lifetime` seconds of the process rather than once per delivery.
 *
 * The keys stay in memory only, never in a shared cache, where they would outlive the process and be readable by
 * whoever reads the cache. A failure of the source is not remembered: the next delivery asks again. A rotation
 * reaches a running worker within one lifetime, which the old key, still signing beside the new one, covers.
 */
final class CachedSigningKeySource implements SigningKeySource
{
    /** @var array{SigningKeys, DateTimeImmutable}|null the keys last given, and when they expire */
    private ?array $remembered = null;

    public function __construct(
        private readonly SigningKeySource $source,
        private readonly ClockInterface $clock,
        private readonly int $lifetime = 300,
    ) {
        if ($lifetime < 1) {
            throw new InvalidArgumentException(\sprintf('The signing keys are kept at least 1 second, not %d.', $lifetime));
        }
    }

    public function signingKeys(): SigningKeys
    {
        $now = $this->clock->now();

        if (null !== $this->remembered && $now < $this->remembered[1]) {
            return $this->remembered[0];
        }

        $keys = $this->source->signingKeys();
        $this->remembered = [$keys, $now->modify(\sprintf('+%d seconds', $this->lifetime))];

        return $keys;
    }
}
