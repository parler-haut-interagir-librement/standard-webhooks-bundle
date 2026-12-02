<?php

declare(strict_types=1);

namespace Phil\StandardWebhooksBundle\Tests\Unit;

use Phil\StandardWebhooksBundle\PhilStandardWebhooksBundle;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\ConfigurationExtensionInterface;
use Symfony\Component\DependencyInjection\Extension\ExtensionInterface;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\Scheduler\SchedulerBundle;

/**
 * The options of the schedule `phil_standard_webhooks` the bundle prepends to `scheduler.schedules`, and the application's own options
 * passing over them.
 */
#[CoversClass(PhilStandardWebhooksBundle::class)]
final class ScheduleOptionsTest extends TestCase
{
    public function testTheScheduleIsStatefulAndRunsTheLastMissedRunOnly(): void
    {
        self::assertSame(
            ['stateful' => true, 'process_only_last_missed_run' => true, 'cache_pool' => null, 'lock_factory' => null],
            $this->schedules([])['phil_standard_webhooks'],
        );
    }

    public function testTheApplicationPassesOverTheOptions(): void
    {
        $schedule = $this->schedules([['schedules' => ['phil_standard_webhooks' => ['stateful' => false, 'process_only_last_missed_run' => false, 'lock_factory' => 'app.locks']]]])['phil_standard_webhooks'];

        self::assertFalse($schedule['stateful']);
        self::assertFalse($schedule['process_only_last_missed_run']);
        self::assertSame('app.locks', $schedule['lock_factory']);
    }

    public function testTheApplicationKeepsTheOptionsItDoesNotName(): void
    {
        $schedule = $this->schedules([['schedules' => ['phil_standard_webhooks' => ['cache_pool' => 'cache.shared']]]])['phil_standard_webhooks'];

        self::assertTrue($schedule['stateful']);
        self::assertTrue($schedule['process_only_last_missed_run']);
        self::assertSame('cache.shared', $schedule['cache_pool']);
    }

    public function testNothingIsPrependedWithoutTheScheduler(): void
    {
        $builder = $this->builder();
        $this->prepend($builder);

        self::assertSame([], $builder->getExtensionConfig('scheduler'));
    }

    /**
     * @param list<array<string, mixed>> $applicationConfigs
     *
     * @return array<string, array<string, mixed>>
     */
    private function schedules(array $applicationConfigs): array
    {
        $builder = $this->builder();
        $scheduler = new SchedulerBundle()->getContainerExtension();
        self::assertInstanceOf(ExtensionInterface::class, $scheduler);
        self::assertInstanceOf(ConfigurationExtensionInterface::class, $scheduler);
        $builder->registerExtension($scheduler);

        foreach ($applicationConfigs as $applicationConfig) {
            $builder->loadFromExtension('scheduler', $applicationConfig);
        }

        $this->prepend($builder);
        $configs = $builder->getExtensionConfig('scheduler');
        $configuration = $scheduler->getConfiguration($configs, $builder);
        self::assertInstanceOf(ConfigurationInterface::class, $configuration);

        /** @var array{schedules: array<string, array<string, mixed>>} $config */
        $config = new Processor()->processConfiguration($configuration, $configs);

        return $config['schedules'];
    }

    private function builder(): ContainerBuilder
    {
        return new ContainerBuilder(new ParameterBag(['kernel.environment' => 'test', 'kernel.debug' => false, 'kernel.bundles' => [], 'kernel.bundles_metadata' => [], 'kernel.project_dir' => sys_get_temp_dir(), 'kernel.build_dir' => sys_get_temp_dir()]));
    }

    private function prepend(ContainerBuilder $builder): void
    {
        $extension = new PhilStandardWebhooksBundle()->getContainerExtension();
        self::assertInstanceOf(PrependExtensionInterface::class, $extension);
        $builder->registerExtension($extension);
        $extension->prepend($builder);
    }
}
