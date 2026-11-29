<?php

declare(strict_types=1);

namespace Phil\StandardWebhooksBundle\Infrastructure\Webhook;

use Override;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;

/**
 * When the bundle signs the deliveries of `webhook.transport` and private networks are not allowed, wraps the HTTP
 * client of that transport in `NoPrivateNetworkHttpClient`, as `WebhookSender` wraps its own: a host that resolves to
 * a loopback, private, link-local or reserved address is refused before anything is sent. A client the component
 * already guards (`webhook.no_private_network`) is left as it is, and so is a transport without a client, which the
 * component reports itself.
 */
final class GuardWebhookClientPass implements CompilerPassInterface
{
    /**
     * Whether the client is to be guarded, set by the bundle's extension.
     */
    public const string PARAMETER = '.phil_standard_webhooks.guard_webhook_client';

    public const string CLIENT = 'phil_standard_webhooks.webhook_http_client';

    /**
     * The client the component guards itself, with `webhook.no_private_network`.
     */
    private const string COMPONENT_GUARDED_CLIENT = 'webhook.http_client';

    #[Override]
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasParameter(self::PARAMETER) || true !== $container->getParameter(self::PARAMETER) || !$container->hasDefinition('webhook.transport')) {
            return;
        }

        $transport = $container->getDefinition('webhook.transport');
        $client = $transport->getArguments()[0] ?? null;

        if (!$client instanceof Reference || self::COMPONENT_GUARDED_CLIENT === (string) $client || !$container->has((string) $client)) {
            return;
        }

        $container->register(self::CLIENT, NoPrivateNetworkHttpClient::class)
            ->setArguments([$client])
            ->addTag('kernel.reset', ['method' => 'reset']);
        $transport->replaceArgument(0, new Reference(self::CLIENT));
    }
}
