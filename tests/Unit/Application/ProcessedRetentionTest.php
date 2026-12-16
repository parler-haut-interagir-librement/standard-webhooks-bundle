<?php

declare(strict_types=1);

namespace Phil\StandardWebhooksBundle\Tests\Unit\Application;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Phil\StandardWebhooksBundle\Application\ProcessedRetention;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ProcessedRetention::class)]
final class ProcessedRetentionTest extends TestCase
{
    public function testAWeekByDefault(): void
    {
        $retention = ProcessedRetention::of(ProcessedRetention::DEFAULT, 300);

        self::assertSame('P7D', ProcessedRetention::DEFAULT);
        self::assertSame(604_800, $retention->seconds);
        self::assertSame('2026-11-25 12:00:00', $retention->before(new DateTimeImmutable('2026-12-02 12:00 UTC'))->format('Y-m-d H:i:s'));
    }

    public function testTwiceTheToleranceIsTheShortestRetention(): void
    {
        self::assertSame(600, ProcessedRetention::of('PT10M', 300)->seconds);
        self::assertSame(2, ProcessedRetention::of('PT2S', 1)->seconds);

        foreach ([['PT9M59S', 300, 'A retention of PT9M59S, 599 seconds, is shorter than twice the timestamp tolerance, 600 seconds'], ['PT5M', 300, '300 seconds, is shorter than twice the timestamp tolerance, 600 seconds'], ['PT0S', 1, '0 seconds, is shorter than twice the timestamp tolerance, 2 seconds']] as [$duration, $tolerance, $message]) {
            try {
                ProcessedRetention::of($duration, $tolerance);
                self::fail($duration);
            } catch (InvalidArgumentException $invalidArgumentException) {
                self::assertStringContainsString($message, $invalidArgumentException->getMessage());
            }
        }
    }

    public function testEachPartOfADurationCounts(): void
    {
        self::assertSame(365 * 86_400 + 31 * 86_400 + 7 * 86_400 + 86_400 + 3600 + 60 + 1, ProcessedRetention::of('P1Y1M1W1DT1H1M1S', 300)->seconds);
        self::assertSame(3600, ProcessedRetention::of('PT1H', 300)->seconds);
        self::assertSame(999_999_999, ProcessedRetention::of('PT999999999S', 300)->seconds);
    }

    public function testAMonthCountsFromTheEpoch(): void
    {
        self::assertSame(31 * 86_400, ProcessedRetention::of('P1M', 300)->seconds);
        self::assertSame('2026-11-01 12:00:00', ProcessedRetention::of('P1M', 300)->before(new DateTimeImmutable('2026-12-02 12:00 UTC'))->format('Y-m-d H:i:s'));
    }

    /**
     * A tolerance of 15.5 days validates a month as 31 days, twice the tolerance: subtracted on the calendar from
     * March 1st, the same month was 28 days, and an id was forgotten while a replay of its delivery was still accepted.
     */
    public function testTheIdsAreForgottenAfterTheSecondsCheckedAgainstTheTolerance(): void
    {
        $retention = ProcessedRetention::of('P1M', 1_339_200);
        $now = new DateTimeImmutable('2027-03-01 00:00 UTC');

        self::assertSame($now->getTimestamp() - 2 * 1_339_200, $retention->before($now)->getTimestamp());
        self::assertSame('2027-01-29 00:00:00', $retention->before($now)->format('Y-m-d H:i:s'));
    }

    public function testADayIsItsSecondsAcrossAChangeOfOffset(): void
    {
        $now = new DateTimeImmutable('2026-03-08 12:00', new DateTimeZone('America/Toronto'));
        $before = ProcessedRetention::of('P1D', 300)->before($now);

        self::assertSame($now->getTimestamp() - 86_400, $before->getTimestamp());
        self::assertSame('America/Toronto', $before->getTimezone()->getName());
    }

    public function testADurationThatIsNotOneIsRefusedAndQuotedBounded(): void
    {
        foreach (['7 days' => '"7 days" is not one', '' => '"" is not one', str_repeat('P', 150) => '"'.str_repeat('P', 100).'" is not one', "P1D\n" => '"P1D\n" is not one', 'P' => '"P" is not one', 'PT' => '"PT" is not one', 'P1DT' => '"P1DT" is not one', 'P1234567890D' => '"P1234567890D" is not one', '-P1D' => '"-P1D" is not one', 'xP1D' => '"xP1D" is not one', 'P1H' => '"P1H" is not one'] as $duration => $message) {
            try {
                ProcessedRetention::of($duration, 300);
                self::fail($duration);
            } catch (InvalidArgumentException $invalidArgumentException) {
                self::assertStringContainsString('A retention is an ISO 8601 duration, such as "P7D"; '.$message, $invalidArgumentException->getMessage());
            }
        }
    }
}
