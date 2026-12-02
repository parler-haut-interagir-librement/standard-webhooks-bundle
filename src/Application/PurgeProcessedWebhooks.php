<?php

declare(strict_types=1);

namespace Phil\StandardWebhooksBundle\Application;

/**
 * Forgets the processed ids older than the configured `processed_retention`; sent once a day by the schedule
 * `phil_standard_webhooks`. It carries nothing: the handler reads the clock and the retention.
 */
final readonly class PurgeProcessedWebhooks
{
}
