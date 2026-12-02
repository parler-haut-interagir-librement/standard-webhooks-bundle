<?php

declare(strict_types=1);

namespace Phil\StandardWebhooksBundle\Tests\Unit\Infrastructure;

use DateTimeImmutable;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Phil\StandardWebhooks\WebhookId;
use Phil\StandardWebhooksBundle\Application\ProcessedRetention;
use Phil\StandardWebhooksBundle\Application\PurgeProcessedWebhooks;
use Phil\StandardWebhooksBundle\Infrastructure\Doctrine\DbalProcessedWebhooks;
use Phil\StandardWebhooksBundle\Infrastructure\Doctrine\ProcessedWebhookTable;
use Phil\StandardWebhooksBundle\Infrastructure\Messenger\PurgeProcessedWebhooksHandler;
use Phil\StandardWebhooksBundle\Infrastructure\Scheduler\ProcessedWebhooksSchedule;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\Trigger\PeriodicalTrigger;

#[CoversClass(PurgeProcessedWebhooksHandler::class)]
#[CoversClass(ProcessedWebhooksSchedule::class)]
#[CoversClass(PurgeProcessedWebhooks::class)]
final class PurgeProcessedWebhooksTest extends TestCase
{
    public function testTheIdsOlderThanTheRetentionAreForgotten(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        foreach ($connection->getDatabasePlatform()->getCreateTablesSQL(ProcessedWebhookTable::configure(Schema::editor()->create())->getTables()) as $sql) {
            $connection->executeStatement($sql);
        }

        $clock = new MockClock('2026-12-02 12:00 UTC');
        $processed = new DbalProcessedWebhooks($connection);
        self::assertTrue($processed->claim(WebhookId::fromString('msg_old'), $clock->now()->modify('-8 days')));
        self::assertTrue($processed->forReceiver('partner')->claim(WebhookId::fromString('msg_recent'), $clock->now()->modify('-1 hour')));

        $handler = new PurgeProcessedWebhooksHandler($processed, ProcessedRetention::of(ProcessedRetention::DEFAULT, 300), $clock);

        self::assertSame(1, $handler());
        self::assertSame(['msg_recent'], $connection->fetchFirstColumn('SELECT id FROM phil_standard_webhooks_processed'));
        self::assertSame(0, $handler(), 'A second run finds nothing more to forget.');
    }

    public function testThePurgeIsSentOnceADay(): void
    {
        $messages = new ProcessedWebhooksSchedule()->getSchedule()->getRecurringMessages();

        self::assertSame('phil_standard_webhooks', ProcessedWebhooksSchedule::NAME);
        self::assertCount(1, $messages);
        $trigger = $messages[0]->getTrigger();
        self::assertInstanceOf(PeriodicalTrigger::class, $trigger);
        self::assertSame('every 1 day', (string) $trigger);
        self::assertEquals([new PurgeProcessedWebhooks()], iterator_to_array($messages[0]->getMessages(new MessageContext('phil_standard_webhooks', 'id', $trigger, new DateTimeImmutable())), false));
    }
}
