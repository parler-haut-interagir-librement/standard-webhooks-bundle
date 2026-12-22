<?php

declare(strict_types=1);

namespace Phil\StandardWebhooksBundle\Tests\Unit\Infrastructure\Keys;

use Countable;
use InvalidArgumentException;
use Phil\StandardWebhooks\HmacSecret;
use Phil\StandardWebhooksBundle\Application\SigningKeys;
use Phil\StandardWebhooksBundle\Application\SigningKeySource;
use Phil\StandardWebhooksBundle\Infrastructure\Keys\CachedSigningKeySource;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Clock\MockClock;

#[CoversClass(CachedSigningKeySource::class)]
final class CachedSigningKeySourceTest extends TestCase
{
    public function testTheSourceIsAskedOncePerLifetime(): void
    {
        $first = new SigningKeys(HmacSecret::generate());
        $rotated = new SigningKeys(HmacSecret::generate());
        $source = $this->source($first, $rotated);
        $clock = new MockClock('2026-12-08 12:00:00');
        $cached = new CachedSigningKeySource($source, $clock, 60);

        self::assertSame($first, $cached->signingKeys());
        $clock->sleep(59);
        self::assertSame($first, $cached->signingKeys(), 'Within the lifetime, the keys in memory are given.');
        self::assertCount(1, $source);

        $clock->sleep(1);
        self::assertSame($rotated, $cached->signingKeys(), 'At the end of the lifetime, the source is asked again.');
        $clock->sleep(59);
        self::assertSame($rotated, $cached->signingKeys(), 'The lifetime starts again from the second answer.');
        self::assertCount(2, $source);
    }

    public function testTheLifetimeIsFiveMinutesByDefault(): void
    {
        $source = $this->source(new SigningKeys(), new SigningKeys());
        $clock = new MockClock('2026-12-08 12:00:00');
        $cached = new CachedSigningKeySource($source, $clock);

        $cached->signingKeys();

        $clock->sleep(299);
        $cached->signingKeys();
        self::assertCount(1, $source);
        $clock->sleep(1);
        $cached->signingKeys();
        self::assertCount(2, $source);
    }

    public function testAFailureOfTheSourceIsNotRemembered(): void
    {
        $keys = new SigningKeys(HmacSecret::generate());
        $source = $this->source(new RuntimeException('The vault is down.'), $keys);
        $cached = new CachedSigningKeySource($source, new MockClock('2026-12-08 12:00:00'), 60);

        try {
            $cached->signingKeys();
            self::fail('The failure of the source reaches the sender.');
        } catch (RuntimeException $runtimeException) {
            self::assertSame('The vault is down.', $runtimeException->getMessage());
        }

        self::assertSame($keys, $cached->signingKeys(), 'The next delivery asks the source again.');
    }

    public function testTheLastKeysStandInForAFailingStoreDuringTheGrace(): void
    {
        $keys = new SigningKeys(HmacSecret::generate());
        $restored = new SigningKeys(HmacSecret::generate());
        $down = new RuntimeException('The vault is down.');
        $source = $this->source($keys, $down, $down, $down, $restored);
        $clock = new MockClock('2026-12-16 12:00:00');
        $cached = new CachedSigningKeySource($source, $clock, 60, 150);

        $cached->signingKeys();

        $clock->sleep(60);
        self::assertSame($keys, $cached->signingKeys(), 'The store fails at the end of the lifetime: the last keys sign.');
        self::assertCount(2, $source);
        $clock->sleep(59);
        self::assertSame($keys, $cached->signingKeys(), 'Meanwhile, the store is not asked again before one more lifetime.');
        self::assertCount(2, $source);
        $clock->sleep(1);
        self::assertSame($keys, $cached->signingKeys(), 'One lifetime after the failure, the store is asked again.');
        self::assertCount(3, $source);
        $clock->sleep(60);
        self::assertSame($keys, $cached->signingKeys());
        self::assertCount(4, $source);
        $clock->sleep(29);
        self::assertSame($keys, $cached->signingKeys());
        self::assertCount(4, $source);
        $clock->sleep(1);
        self::assertSame($restored, $cached->signingKeys(), 'The store is asked again at the end of the grace, not one lifetime after its last failure.');
        self::assertCount(5, $source);
    }

    public function testPastTheGraceTheFailureReachesTheCaller(): void
    {
        $keys = new SigningKeys(HmacSecret::generate());
        $down = new RuntimeException('The vault is down.');
        $clock = new MockClock('2026-12-16 12:00:00');
        $cached = new CachedSigningKeySource($this->source($keys, $down, $down, $down), $clock, 60, 100);

        $cached->signingKeys();

        $clock->sleep(60);
        self::assertSame($keys, $cached->signingKeys());
        $clock->sleep(60);
        self::assertSame($keys, $cached->signingKeys(), 'Within the grace, the last keys still sign.');
        $clock->sleep(40);

        $this->expectExceptionObject($down);

        $cached->signingKeys();
    }

    public function testWithoutGraceAFailureReachesTheCallerAtOnce(): void
    {
        $down = new RuntimeException('The vault is down.');
        $clock = new MockClock('2026-12-16 12:00:00');
        $cached = new CachedSigningKeySource($this->source(new SigningKeys(), $down), $clock, 60, 0);

        $cached->signingKeys();

        $clock->sleep(60);

        $this->expectExceptionObject($down);

        $cached->signingKeys();
    }

    public function testTheGraceIsFifteenMinutesByDefault(): void
    {
        $keys = new SigningKeys(HmacSecret::generate());
        $down = new RuntimeException('The vault is down.');
        $clock = new MockClock('2026-12-16 12:00:00');
        $cached = new CachedSigningKeySource($this->source($keys, $down, $down), $clock);

        $cached->signingKeys();

        $clock->sleep(300 + 899);
        self::assertSame($keys, $cached->signingKeys());
        $clock->sleep(1);

        $this->expectExceptionObject($down);

        $cached->signingKeys();
    }

    public function testAnErrorOtherThanAnUnavailableStoreIsNeverCoveredByTheGrace(): void
    {
        $misconfigured = new InvalidArgumentException('A signing key starts with "whsk_" or "whsec_".');
        $clock = new MockClock('2026-12-16 12:00:00');
        $cached = new CachedSigningKeySource($this->source(new SigningKeys(), $misconfigured), $clock, 60);

        $cached->signingKeys();

        $clock->sleep(60);

        $this->expectExceptionObject($misconfigured);

        $cached->signingKeys();
    }

    public function testTheGraceIsZeroSecondsAtLeast(): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('The grace of the signing keys is 0 seconds or more, not -1.'));

        new CachedSigningKeySource(new SigningKeys(), new MockClock(), 60, -1);
    }

    public function testTheLifetimeIsOneSecondAtLeast(): void
    {
        self::assertTrue(new CachedSigningKeySource(new SigningKeys(), new MockClock(), 1)->signingKeys()->isEmpty(), 'A lifetime of one second is accepted.');

        $this->expectExceptionObject(new InvalidArgumentException('The signing keys are kept at least 1 second, not 0.'));

        new CachedSigningKeySource(new SigningKeys(), new MockClock(), 0);
    }

    /**
     * A source that gives its answers in turn, and counts how often it is asked.
     */
    private function source(InvalidArgumentException|RuntimeException|SigningKeys ...$answers): SigningKeySource&Countable
    {
        return new class(array_values($answers)) implements SigningKeySource, Countable {
            /** @var int<0, max> */
            private int $calls = 0;

            /**
             * @param list<InvalidArgumentException|RuntimeException|SigningKeys> $answers
             */
            public function __construct(private readonly array $answers)
            {
            }

            public function signingKeys(): SigningKeys
            {
                $answer = $this->answers[$this->calls++];

                if (!$answer instanceof SigningKeys) {
                    throw $answer;
                }

                return $answer;
            }

            /**
             * @return int<0, max>
             */
            public function count(): int
            {
                return $this->calls;
            }
        };
    }

    public function testTheKeysAreKeptForTheirLengthWhenTheClocksGoBack(): void
    {
        $clock = new MockClock('2026-11-01 01:59:30', 'America/Toronto');
        $source = $this->source(new SigningKeys(), new SigningKeys());
        $cached = new CachedSigningKeySource($source, $clock, 60, 0);
        $cached->signingKeys();

        $clock->sleep(60);
        $cached->signingKeys();

        self::assertCount(2, $source);
    }
}
