<?php

declare(strict_types=1);

namespace Phil\StandardWebhooksBundle\Tests\Unit\Infrastructure;

use Phil\StandardWebhooks\WebhookId;
use Phil\StandardWebhooksBundle\Infrastructure\Http\DeliveryFailed;
use Phil\StandardWebhooksBundle\Infrastructure\Http\UnacknowledgedAnswer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

#[CoversClass(UnacknowledgedAnswer::class)]
#[CoversClass(DeliveryFailed::class)]
final class UnacknowledgedAnswerTest extends TestCase
{
    /**
     * @return iterable<string, array{int, string|null, bool, int|null}>
     */
    public static function answers(): iterable
    {
        yield '408 without a wait' => [408, null, true, null];
        yield '408 with a wait' => [408, '5', true, 5];
        yield '429 without a wait' => [429, null, true, null];
        yield '429 with a wait' => [429, '120', true, 120];
        yield '500 with a wait' => [500, '1', true, 1];
        yield '503 with a wait' => [503, '30', true, 30];
        yield 'a permanent refusal keeps no wait' => [404, '120', false, null];
        yield 'a redirect keeps no wait' => [301, '120', false, null];
        yield 'white space around the seconds' => [429, " \t120\t ", true, 120];
        yield 'no wait at all' => [429, '0', true, null];
        yield 'a day' => [429, '86400', true, 86_400];
        yield 'more than a day' => [429, '86401', true, 86_400];
        yield 'more than an integer holds' => [429, '99999999999999999999999', true, 86_400];
        yield 'a negative number' => [429, '-5', true, null];
        yield 'a decimal number' => [429, '1.5', true, null];
        yield 'an empty value' => [429, '', true, null];
        yield 'words' => [429, 'tomorrow', true, null];
        yield 'a date' => [429, 'Tue, 03 Nov 2026 12:02:00 GMT', true, 120];
        yield 'a date within white space' => [503, ' Tue, 03 Nov 2026 12:00:01 GMT ', true, 1];
        yield 'the present' => [429, 'Tue, 03 Nov 2026 12:00:00 GMT', true, null];
        yield 'a past date' => [429, 'Tue, 03 Nov 2026 11:00:00 GMT', true, null];
        yield 'a date years away' => [429, 'Fri, 03 Nov 2028 12:00:00 GMT', true, 86_400];
        yield 'a date in an obsolete form' => [429, 'Tue Nov  3 12:02:00 2026', true, null];
        yield 'a date after other words' => [429, 'after Tue, 03 Nov 2026 12:02:00 GMT', true, null];
        yield 'a date before other words' => [429, 'Tue, 03 Nov 2026 12:02:00 GMT or later', true, null];
        yield 'a date with the wrong day of the week' => [429, 'Mon, 03 Nov 2026 12:02:00 GMT', true, null];
        yield 'a day the month does not have' => [429, 'Sat, 31 Nov 2026 12:00:00 GMT', true, null];
        yield 'an hour the day does not have' => [429, 'Tue, 03 Nov 2026 24:00:00 GMT', true, null];
        yield 'a date of no month' => [429, 'Tue, 03 Xyz 2026 12:02:00 GMT', true, null];
    }

    #[DataProvider('answers')]
    public function testAnAnswerGivesItsFailureAndTheWaitItAsksFor(int $status, ?string $retryAfter, bool $retryable, ?int $seconds): void
    {
        $logger = new BufferingLogger();

        $failure = $this->failure(new UnacknowledgedAnswer(new MockClock('2026-11-03 12:00 UTC'), $logger), $status, $retryAfter);

        self::assertSame(['msg_1', $status, $retryable, $seconds], [$failure->id->value, $failure->status, $failure->retryable, $failure->retryAfter]);
        self::assertSame(
            null === $seconds ? [] : [['notice', 'The webhook {id} was answered {status}: its receiver asks to retry after {retry_after} seconds.', ['id' => 'msg_1', 'status' => $status, 'retry_after' => $seconds]]],
            $logger->cleanLogs(),
        );
    }

    public function testWithoutAClockOnlyANumberOfSecondsIsReadAndWithoutALoggerNothingFails(): void
    {
        $answer = new UnacknowledgedAnswer(null, null);

        self::assertSame(120, $this->failure($answer, 429, '120')->retryAfter);
        self::assertNull($this->failure($answer, 429, 'Tue, 03 Nov 2026 12:02:00 GMT')->retryAfter);
    }

    private function failure(UnacknowledgedAnswer $answer, int $status, ?string $retryAfter): DeliveryFailed
    {
        $client = new MockHttpClient(new MockResponse('', ['http_code' => $status, 'response_headers' => null === $retryAfter ? [] : ['Retry-After' => $retryAfter]]));
        $response = $client->request('POST', 'https://hooks.example/hook', ['max_redirects' => 0]);
        $response->getStatusCode();

        return $answer->failure(WebhookId::fromString('msg_1'), $response);
    }
}
