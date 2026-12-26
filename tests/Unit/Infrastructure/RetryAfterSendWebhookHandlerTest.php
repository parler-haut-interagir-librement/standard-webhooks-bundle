<?php

declare(strict_types=1);

namespace Phil\StandardWebhooksBundle\Tests\Unit\Infrastructure;

use Phil\StandardWebhooks\WebhookId;
use Phil\StandardWebhooksBundle\Infrastructure\Http\DeliveryFailed;
use Phil\StandardWebhooksBundle\Infrastructure\Messenger\RetryAfterSendWebhookHandler;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Webhook\Messenger\SendWebhookHandler;
use Symfony\Component\Webhook\Messenger\SendWebhookMessage;
use Symfony\Component\Webhook\Server\TransportInterface;
use Symfony\Component\Webhook\Subscriber;

#[CoversClass(RetryAfterSendWebhookHandler::class)]
final class RetryAfterSendWebhookHandlerTest extends TestCase
{
    public function testADeliveryIsHandedToTheComponentsHandler(): void
    {
        $transport = $this->transport(null);
        $event = $this->event();

        $this->handler($transport)(new SendWebhookMessage(new Subscriber('https://hooks.example/hook', 'kept'), $event));

        self::assertSame([$event], $transport->sent);
    }

    public function testTheWaitTheReceiverAsksForIsTheDelayOfTheRetryWithoutForcingIt(): void
    {
        $failure = DeliveryFailed::answered(WebhookId::fromString('msg_1'), 429, 120);

        try {
            $this->handler($this->transport($failure))($this->message());
            self::fail('The delivery was acknowledged.');
        } catch (RecoverableMessageHandlingException $recoverableMessageHandlingException) {
            self::assertSame([120_000, false, $failure, 'The webhook msg_1 was answered 429.'], [$recoverableMessageHandlingException->getRetryDelay(), $recoverableMessageHandlingException->forceRetry(), $recoverableMessageHandlingException->getPrevious(), $recoverableMessageHandlingException->getMessage()]);
        }
    }

    public function testAFailureWithoutAWaitIsLeftToTheRetryStrategy(): void
    {
        $failure = DeliveryFailed::answered(WebhookId::fromString('msg_1'), 429);

        try {
            $this->handler($this->transport($failure))($this->message());
            self::fail('The delivery was acknowledged.');
        } catch (DeliveryFailed $deliveryFailed) {
            self::assertSame($failure, $deliveryFailed);
        }
    }

    private function handler(TransportInterface $transport): RetryAfterSendWebhookHandler
    {
        return new RetryAfterSendWebhookHandler(new SendWebhookHandler($transport));
    }

    /**
     * @return TransportInterface&object{sent: list<RemoteEvent>}
     */
    private function transport(?DeliveryFailed $failure): TransportInterface
    {
        return new class($failure) implements TransportInterface {
            /** @var list<RemoteEvent> */
            public array $sent = [];

            public function __construct(private readonly ?DeliveryFailed $failure)
            {
            }

            public function send(Subscriber $subscriber, RemoteEvent $event): void
            {
                if ($this->failure instanceof DeliveryFailed) {
                    throw $this->failure;
                }

                $this->sent[] = $event;
            }
        };
    }

    private function message(): SendWebhookMessage
    {
        return new SendWebhookMessage(new Subscriber('https://hooks.example/hook', 'kept'), $this->event());
    }

    private function event(): RemoteEvent
    {
        return new RemoteEvent('invoice.paid', 'msg_1', []);
    }
}
