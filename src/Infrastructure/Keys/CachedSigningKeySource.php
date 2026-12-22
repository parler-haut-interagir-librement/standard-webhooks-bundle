<?php

declare(strict_types=1);

namespace Phil\StandardWebhooksBundle\Infrastructure\Keys;

use DateInterval;
use DateTimeImmutable;
use InvalidArgumentException;
use Phil\StandardWebhooksBundle\Application\SigningKeys;
use Phil\StandardWebhooksBundle\Application\SigningKeySource;
use Psr\Clock\ClockInterface;
use RuntimeException;

/**
 * A remote source of signing keys, asked once per `$lifetime` seconds of the process rather than once per delivery.
 *
 * The keys stay in memory only, never in a shared cache, where they would outlive the process and be readable by
 * whoever reads the cache. A rotation reaches a running worker within one lifetime, which the old key, still signing
 * beside the new one, covers.
 *
 * When the store is down, the last keys it gave keep signing for `$grace` seconds past their lifetime, the store being
 * asked again once per lifetime meanwhile: no key used is older than the lifetime and the grace together. Past the
 * grace, or before any answer, the failure reaches the caller and is not remembered: the next delivery asks again.
 */
final class CachedSigningKeySource implements SigningKeySource
{
    /**
     * @var array{SigningKeys, DateTimeImmutable, DateTimeImmutable}|null the keys last given, when the source is asked
     *                                                                    again, and until when they stand in for a
     *                                                                    failing source
     */
    private ?array $remembered = null;

    public function __construct(
        private readonly SigningKeySource $source,
        private readonly ClockInterface $clock,
        private readonly int $lifetime = 300,
        private readonly int $grace = 900,
    ) {
        if ($lifetime < 1) {
            throw new InvalidArgumentException(\sprintf('The signing keys are kept at least 1 second, not %d.', $lifetime));
        }

        if ($grace < 0) {
            throw new InvalidArgumentException(\sprintf('The grace of the signing keys is 0 seconds or more, not %d.', $grace));
        }
    }

    /**
     * @throws RuntimeException the failure of the source, past the grace of the last keys it gave
     */
    public function signingKeys(): SigningKeys
    {
        $now = $this->clock->now();

        if (null !== $this->remembered && $now < $this->remembered[1]) {
            return $this->remembered[0];
        }

        try {
            $keys = $this->source->signingKeys();
        } catch (RuntimeException $runtimeException) {
            if (null === $this->remembered || $now >= $this->remembered[2]) {
                throw $runtimeException;
            }

            $this->remembered[1] = min($this->later($now, $this->lifetime), $this->remembered[2]);

            return $this->remembered[0];
        }

        $expiry = $this->later($now, $this->lifetime);
        $this->remembered = [$keys, $expiry, $this->later($expiry, $this->grace)];

        return $keys;
    }

    private function later(DateTimeImmutable $moment, int $seconds): DateTimeImmutable
    {
        return $moment->add(new DateInterval(\sprintf('PT%dS', $seconds)));
    }
}
