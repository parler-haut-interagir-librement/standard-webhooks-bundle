<?php

declare(strict_types=1);

namespace Phil\StandardWebhooksBundle\Infrastructure\Messenger;

use Phil\StandardWebhooksBundle\Infrastructure\Http\DeliveryFailed;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Webhook\Messenger\SendWebhookHandler;
use Symfony\Component\Webhook\Messenger\SendWebhookMessage;

/**
 * The decorator of the Webhook component's message handler that hands Messenger the `Retry-After` of a receiver: the
 * wait it asks for replaces the delay of the retry strategy, whose `max_retries` still bounds the attempts. A failure
 * that is not `retryable` is not retried. In both cases the `DeliveryFailed` is the previous exception; a retryable one
 * without a wait is thrown as it is.
 */
final readonly class RetryAfterSendWebhookHandler
{
    public function __construct(
        private SendWebhookHandler $handler,
    ) {
    }

    /**
     * @throws DeliveryFailed                        when the delivery failed without a wait asked for
     * @throws RecoverableMessageHandlingException   when the receiver asked to retry after a wait
     * @throws UnrecoverableMessageHandlingException when the same delivery would fail the same way
     */
    public function __invoke(SendWebhookMessage $message): void
    {
        try {
            ($this->handler)($message);
        } catch (DeliveryFailed $deliveryFailed) {
            if (!$deliveryFailed->retryable) {
                throw new UnrecoverableMessageHandlingException($deliveryFailed->getMessage(), previous: $deliveryFailed);
            }

            if (null === $deliveryFailed->retryAfter) {
                throw $deliveryFailed;
            }

            // Forcing the retry would let a receiver that always answers 429 be retried without end.
            throw new RecoverableMessageHandlingException($deliveryFailed->getMessage(), previous: $deliveryFailed, retryDelay: $deliveryFailed->retryAfter * 1000, forceRetry: false);
        }
    }
}
