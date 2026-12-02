<?php

declare(strict_types=1);

namespace Phil\StandardWebhooksBundle\Infrastructure\Scheduler;

use Override;
use Phil\StandardWebhooksBundle\Application\PurgeProcessedWebhooks;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

/**
 * The schedule `phil_standard_webhooks`, run by `messenger:consume scheduler_phil_standard_webhooks`: once a day, the
 * purge of the processed ids older than `processed_retention`.
 */
final readonly class ProcessedWebhooksSchedule implements ScheduleProviderInterface
{
    public const string NAME = 'phil_standard_webhooks';

    private const string DAILY = '1 day';

    #[Override]
    public function getSchedule(): Schedule
    {
        return new Schedule()->add(RecurringMessage::every(self::DAILY, new PurgeProcessedWebhooks()));
    }
}
