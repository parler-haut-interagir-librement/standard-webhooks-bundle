<?php

declare(strict_types=1);

namespace Phil\StandardWebhooksBundle\Infrastructure\Http;

use DateTimeImmutable;
use DateTimeZone;
use Phil\StandardWebhooks\WebhookId;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Turns an answer outside `2xx` into its `DeliveryFailed`, with the wait its `Retry-After` asks for, which is logged.
 *
 * The header comes from a third party: the wait is held to `MAX_RETRY_AFTER`, so that a receiver cannot park its
 * deliveries in the sender's queue for years, and only the number of seconds is logged.
 *
 * @internal
 */
final readonly class UnacknowledgedAnswer
{
    public const int MAX_RETRY_AFTER = 86_400;

    /** The IMF-fixdate of RFC 9110 § 5.6.7; the obsolete forms are not read. */
    private const string HTTP_DATE = 'D, d M Y H:i:s \G\M\T';

    private const string HTTP_DATE_SHAPE = '/^[A-Z][a-z]{2}, \d{2} [A-Z][a-z]{2} \d{4} \d{2}:\d{2}:\d{2} GMT$/D';

    public function __construct(
        private ?ClockInterface $clock,
        private ?LoggerInterface $logger,
    ) {
    }

    public function failure(WebhookId $id, ResponseInterface $response): DeliveryFailed
    {
        $failure = DeliveryFailed::answered($id, $response->getStatusCode(), $this->seconds($response->getHeaders(false)['retry-after'][0] ?? ''));

        if (null !== $failure->retryAfter) {
            $this->logger?->notice('The webhook {id} was answered {status}: its receiver asks to retry after {retry_after} seconds.', ['id' => $id->value, 'status' => $failure->status, 'retry_after' => $failure->retryAfter]);
        }

        return $failure;
    }

    /**
     * The seconds to wait, from delay-seconds or an HTTP date; null when the value is neither, or asks for no wait.
     */
    private function seconds(string $value): ?int
    {
        $value = trim($value, " \t");

        // A number past PHP_INT_MAX is cast to it.
        $seconds = ctype_digit($value) ? (int) $value : $this->secondsUntil($value);

        return null !== $seconds && $seconds > 0 ? min(self::MAX_RETRY_AFTER, $seconds) : null;
    }

    private function secondsUntil(string $value): ?int
    {
        // The shape is checked first: createFromFormat() throws on a NUL byte.
        if (!$this->clock instanceof ClockInterface || 1 !== preg_match(self::HTTP_DATE_SHAPE, $value)) {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat(self::HTTP_DATE, $value, new DateTimeZone('UTC'));

        // PHP moves an impossible date, or one whose weekday is wrong, to another day.
        return false === $date || $date->format(self::HTTP_DATE) !== $value ? null : $date->getTimestamp() - $this->clock->now()->getTimestamp();
    }
}
