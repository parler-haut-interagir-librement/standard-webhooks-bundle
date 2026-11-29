<?php

declare(strict_types=1);

namespace Phil\StandardWebhooksBundle\Tests\Unit\Infrastructure;

use Phil\StandardWebhooksBundle\Infrastructure\Webhook\GuardWebhookClientPass;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\Webhook\Server\Transport;

#[CoversClass(GuardWebhookClientPass::class)]
final class GuardWebhookClientPassTest extends TestCase
{
    public function testTheClientOfTheTransportIsGuarded(): void
    {
        $container = $this->container(true, 'http_client');

        new GuardWebhookClientPass()->process($container);

        self::assertEquals(new Reference(GuardWebhookClientPass::CLIENT), $container->getDefinition('webhook.transport')->getArgument(0));
        $client = $container->getDefinition(GuardWebhookClientPass::CLIENT);
        self::assertSame(NoPrivateNetworkHttpClient::class, $client->getClass());
        self::assertEquals([new Reference('http_client')], $client->getArguments());
        self::assertSame([['method' => 'reset']], $client->getTag('kernel.reset'));
    }

    public function testTheClientIsLeftAloneOtherwise(): void
    {
        foreach ([
            'private networks allowed' => $this->container(false, 'http_client'),
            'not enabled' => $this->container(null, 'http_client'),
            'guarded by the component' => $this->container(true, 'webhook.http_client'),
            'no client' => $this->container(true, 'missing_client'),
            'a client that is no reference' => $this->container(true, null),
        ] as $case => $container) {
            $before = $container->hasDefinition('webhook.transport') ? $container->getDefinition('webhook.transport')->getArguments() : null;

            new GuardWebhookClientPass()->process($container);

            self::assertFalse($container->hasDefinition(GuardWebhookClientPass::CLIENT), $case);
            self::assertEquals($before, $container->hasDefinition('webhook.transport') ? $container->getDefinition('webhook.transport')->getArguments() : null, $case);
        }
    }

    public function testNothingHappensWithoutTheTransport(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter(GuardWebhookClientPass::PARAMETER, true);

        new GuardWebhookClientPass()->process($container);

        self::assertFalse($container->hasDefinition(GuardWebhookClientPass::CLIENT));
    }

    private function container(?bool $guard, ?string $client): ContainerBuilder
    {
        $container = new ContainerBuilder();

        if (null !== $guard) {
            $container->setParameter(GuardWebhookClientPass::PARAMETER, $guard);
        }

        $container->register('http_client', MockHttpClient::class);
        $container->register('webhook.http_client', NoPrivateNetworkHttpClient::class);
        $container->register('webhook.transport', Transport::class)->setArguments(null === $client ? [] : [new Reference($client)]);

        return $container;
    }
}
