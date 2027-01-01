<?php

declare(strict_types=1);

namespace Phil\StandardWebhooksBundle\Tests\Functional;

use Override;
use Phil\StandardWebhooksBundle\Infrastructure\Messenger\RetryAfterSendWebhookHandler;
use Phil\StandardWebhooksBundle\Infrastructure\Webhook\StandardWebhooksRequestSigner;
use Phil\StandardWebhooksBundle\PhilStandardWebhooksBundle;
use Phil\StandardWebhooksBundle\Tests\Functional\App\TestKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Messenger\Command\ConsumeMessagesCommand;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Webhook\Messenger\SendWebhookMessage;
use Symfony\Component\Webhook\Subscriber;

/**
 * A `SendWebhookMessage` consumed by a Messenger worker: the delay of its retry is the wait its receiver asked for.
 */
#[CoversClass(PhilStandardWebhooksBundle::class)]
#[CoversClass(RetryAfterSendWebhookHandler::class)]
final class WebhookRetryAfterTest extends FunctionalTestCase
{
    private const int STRATEGY_DELAY = 7_000;

    /**
     * @return iterable<string, array{int, array<string, string>, int}>
     */
    public static function answers(): iterable
    {
        yield '429 with a wait' => [429, ['Retry-After' => '120'], 120_000];
        yield '408 with a wait' => [408, ['Retry-After' => '30'], 30_000];
        yield '503 with a wait' => [503, ['Retry-After' => '60'], 60_000];
        yield '429 without a wait' => [429, [], self::STRATEGY_DELAY];
        yield '408 without a wait' => [408, [], self::STRATEGY_DELAY];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('answers')]
    public function testTheRetryWaitsAsLongAsTheReceiverAsks(int $status, array $headers, int $delay): void
    {
        $this->answerWith($status, $headers);
        $this->dispatch();

        $this->consume();

        $sent = $this->queue()->getSent();
        self::assertCount(2, $sent);
        self::assertSame($delay, $sent[1]->last(DelayStamp::class)?->getDelay());
    }

    /**
     * The transport of the test allows one retry.
     */
    public function testAReceiverThatAlwaysAsksToWaitIsNotRetriedPastTheStrategy(): void
    {
        $this->answerWith(429, ['Retry-After' => '1']);
        $this->dispatch();

        $this->consume();
        $retried = $this->queue()->getSent()[1]->withoutAll(DelayStamp::class);
        $this->queue()->reset();
        $this->queue()->send($retried);
        $this->consume();

        self::assertCount(1, $this->queue()->getSent());
        self::assertCount(1, $this->queue()->getRejected());
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function permanentRefusals(): iterable
    {
        yield '404' => [404];
        yield '410' => [410];
    }

    #[DataProvider('permanentRefusals')]
    public function testADeliveryRefusedForGoodIsNotRetried(int $status): void
    {
        $this->answerWith($status, []);
        $this->dispatch();

        $this->consume();

        self::assertCount(1, $this->queue()->getSent());
        self::assertCount(1, $this->queue()->getRejected());
    }

    public function testAnAddressTheSenderRefusesIsNeitherCalledNorRetried(): void
    {
        $client = new MockHttpClient(new MockResponse(''));
        self::getContainer()->set('http_client', $client);
        $this->dispatch('https://127.0.0.1/hook');

        $this->consume();

        self::assertSame(0, $client->getRequestsCount());
        self::assertCount(1, $this->queue()->getSent());
        self::assertCount(1, $this->queue()->getRejected());
    }

    /**
     * @param array<array-key, mixed> $options
     */
    #[Override]
    protected static function createKernel(array $options = []): KernelInterface
    {
        return new TestKernel('test', true, ['webhook_transport' => true], ['framework' => ['messenger' => [
            'transports' => ['webhooks' => ['dsn' => 'in-memory://', 'retry_strategy' => ['max_retries' => 1, 'delay' => self::STRATEGY_DELAY, 'jitter' => 0]]],
            'routing' => [SendWebhookMessage::class => 'webhooks'],
        ]]]);
    }

    /**
     * @param array<string, string> $headers
     */
    private function answerWith(int $status, array $headers): void
    {
        self::getContainer()->set('http_client', new MockHttpClient(static fn (): MockResponse => new MockResponse('', ['http_code' => $status, 'response_headers' => $headers])));
    }

    private function dispatch(string $url = 'http://localhost/webhooks'): void
    {
        $this->service('messenger.default_bus', MessageBusInterface::class)->dispatch(new SendWebhookMessage(
            new Subscriber($url, StandardWebhooksRequestSigner::SUBSCRIBER_SECRET),
            new RemoteEvent('invoice.paid', 'msg_1', ['data' => ['id' => 'inv_1']]),
        ));
    }

    private function consume(): void
    {
        // A reset of the services would empty the queue, and the time limit only ends the worker of a test that would fail.
        new CommandTester($this->service('console.command.messenger_consume_messages', ConsumeMessagesCommand::class))->execute(['receivers' => ['webhooks'], '--limit' => '1', '--time-limit' => '5', '--no-reset' => null]);
    }

    private function queue(): InMemoryTransport
    {
        return $this->service('messenger.transport.webhooks', InMemoryTransport::class);
    }
}
