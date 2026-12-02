<?php

declare(strict_types=1);

namespace Phil\StandardWebhooksBundle\Infrastructure\Messenger;

use Phil\StandardWebhooksBundle\Application\ProcessedRetention;
use Phil\StandardWebhooksBundle\Infrastructure\Doctrine\DbalProcessedWebhooks;
use Psr\Clock\ClockInterface;

/**
 * Forgets the ids, of every receiver, processed longer ago than the retention; it handles `PurgeProcessedWebhooks`,
 * which carries nothing, by the `handles` of its tag.
 */
final readonly class PurgeProcessedWebhooksHandler
{
    public function __construct(
        private DbalProcessedWebhooks $processed,
        private ProcessedRetention $retention,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return int how many ids were forgotten
     */
    public function __invoke(): int
    {
        return $this->processed->purge($this->retention->before($this->clock->now()));
    }
}
