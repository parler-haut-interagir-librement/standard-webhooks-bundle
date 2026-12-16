<?php

declare(strict_types=1);

namespace Phil\StandardWebhooksBundle\Application;

use DateInterval;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * How long a processed id is kept, an ISO 8601 duration such as `P7D`: at least twice the timestamp tolerance.
 *
 * A delivery is accepted while its timestamp is within the tolerance of the clock, before or after it. The first
 * attempt may be processed up to one tolerance before the timestamp, and a replay of the same delivery accepted up to
 * one tolerance after it: an id forgotten sooner than twice the tolerance lets that replay be processed again. Keep it
 * longer than the senders' whole retry schedule too, since every attempt carries the same id.
 */
final readonly class ProcessedRetention
{
    public const string DEFAULT = 'P7D';

    /**
     * An ISO 8601 duration of years, months, weeks, days, hours, minutes and seconds, each of up to nine digits, with
     * at least one; nothing before or after it.
     */
    private const string PATTERN = '/^P(?=\d|T\d)(?:\d{1,9}Y)?(?:\d{1,9}M)?(?:\d{1,9}W)?(?:\d{1,9}D)?(?:T(?=\d)(?:\d{1,9}H)?(?:\d{1,9}M)?(?:\d{1,9}S)?)?$/D';

    private function __construct(
        public int $seconds,
    ) {
    }

    /**
     * @param string $duration         an ISO 8601 duration, such as `P7D` or `PT12H`
     * @param int    $toleranceSeconds the timestamp tolerance of the receiver, in seconds
     *
     * @throws InvalidArgumentException when the duration is not one, or shorter than twice the tolerance
     */
    public static function of(string $duration, int $toleranceSeconds): self
    {
        if (1 !== preg_match(self::PATTERN, $duration)) {
            throw new InvalidArgumentException(\sprintf('A retention is an ISO 8601 duration, such as "P7D"; "%s" is not one.', addcslashes(substr($duration, 0, 100), "\x00..\x1F\x7F")));
        }

        $interval = new DateInterval($duration);

        // A month or a year counted from the epoch, January 1970.
        $seconds = new DateTimeImmutable('@0')->add($interval)->getTimestamp();
        $minimum = 2 * $toleranceSeconds;

        if ($seconds < $minimum) {
            throw new InvalidArgumentException(\sprintf('A retention of %s, %d seconds, is shorter than twice the timestamp tolerance, %d seconds: a replayed delivery would be processed again.', $duration, $seconds, $minimum));
        }

        return new self($seconds);
    }

    /**
     * The moment before which the ids processed are forgotten: the seconds checked against the tolerance, in Unix
     * time, so that no calendar month shorter than 31 days or day shortened by a change of offset forgets an id while
     * its delivery could still be accepted.
     */
    public function before(DateTimeImmutable $now): DateTimeImmutable
    {
        return $now->setTimestamp($now->getTimestamp() - $this->seconds);
    }
}
