<?php

declare(strict_types=1);

namespace Phil\StandardWebhooksBundle\Infrastructure\Http;

use Phil\StandardWebhooks\Exception\WebhookException;
use Phil\StandardWebhooks\WebhookId;
use Phil\Url\ShownAddress;
use RuntimeException;
use Throwable;

/**
 * A delivery the receiver did not acknowledge: an answer outside `2xx`, none, a URL the sender refused to send to, or
 * signing keys the store could not give. `retryable` says whether retrying it later, with the same id, can succeed:
 * after a `408`, a `429`, a `5xx`, no answer or unavailable keys, not after another `4xx` or a refused URL.
 * `retryAfter` is the wait the receiver asked for with `Retry-After`, in seconds, not to be shortened.
 *
 * The message is for the sender's operators: it names the status, or the transport error, which a URL given by a
 * third party must not get back — relayed whole, it would tell that party what answers inside the network. A
 * receiver's URL often carries its own secret in its path or query, and the HTTP client writes the URL into its
 * transport errors: the message keeps each URL as its origin alone (scheme, host and port), `/…` standing for what
 * followed, on one line of at most 500 bytes, and the transport error stays out of the exception chain, named by its
 * class in `cause`, so that neither a log nor a failed message stores the receiver's secret.
 */
final class DeliveryFailed extends RuntimeException implements WebhookException
{
    /** Request Timeout and Too Many Requests: the receiver did not refuse the delivery itself. */
    private const array RETRYABLE_CLIENT_ERRORS = [408, 429];

    private function __construct(
        public readonly WebhookId $id,
        public readonly ?int $status,
        public readonly bool $retryable,
        string $message,
        /**
         * The class of the error behind a delivery that was not answered, or not signed.
         *
         * @var class-string<Throwable>|null
         */
        public readonly ?string $cause = null,
        /**
         * The seconds the receiver asks to wait before a retry, a day at most; null when it asks for none.
         */
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message);
    }

    /**
     * @param int|null $retryAfter the seconds of the answer's `Retry-After`, kept when the failure is retryable
     */
    public static function answered(WebhookId $id, int $status, ?int $retryAfter = null): self
    {
        $retryable = $status >= 500 || \in_array($status, self::RETRYABLE_CLIENT_ERRORS, true);

        return new self($id, $status, $retryable, \sprintf('The webhook %s was answered %d.', $id->value, $status), retryAfter: $retryable ? $retryAfter : null);
    }

    public static function unanswered(WebhookId $id, Throwable $previous): self
    {
        return new self($id, null, true, \sprintf('The webhook %s was not answered: %s', $id->value, self::withoutAddresses($previous->getMessage())), $previous::class);
    }

    /**
     * The store of the signing keys failed past the grace of the last keys it gave. Its error stays out of the chain,
     * named by its class in `cause`: a store's message may carry its own address or credentials.
     */
    public static function unsigned(WebhookId $id, Throwable $previous): self
    {
        return new self($id, null, true, \sprintf('The webhook %s was not sent: its signing keys could not be read.', $id->value), $previous::class);
    }

    public static function refused(WebhookId $id, string $reason): self
    {
        return new self($id, null, false, \sprintf('The webhook %s was not sent: %s.', $id->value, $reason));
    }

    /**
     * The transport error with each URL shown by `ShownAddress::in()`, on one line of at most 500 bytes cut between
     * two characters.
     */
    private static function withoutAddresses(string $error): string
    {
        return mb_strcut(ShownAddress::in(substr($error, 0, 2048)), 0, 500);
    }
}
