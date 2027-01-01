<?php

declare(strict_types=1);

namespace Phil\StandardWebhooksBundle;

use InvalidArgumentException;
use Override;
use Phil\RateLimitBundle\Application\AbuseReporter;
use Phil\SecretsRotationBundle\Application\KeyRings;
use Phil\StandardWebhooksBundle\Application\Library;
use Phil\StandardWebhooksBundle\Application\ProcessedRetention;
use Phil\StandardWebhooksBundle\Application\PurgeProcessedWebhooks;
use Phil\StandardWebhooksBundle\Application\SigningKeys;
use Phil\StandardWebhooksBundle\Application\SigningKeySource;
use Phil\StandardWebhooksBundle\Infrastructure\Console\GenerateKeyCommand;
use Phil\StandardWebhooksBundle\Infrastructure\Doctrine\DbalProcessedWebhooks;
use Phil\StandardWebhooksBundle\Infrastructure\Doctrine\ProcessedWebhookSchemaListener;
use Phil\StandardWebhooksBundle\Infrastructure\Doctrine\ProcessedWebhookTable;
use Phil\StandardWebhooksBundle\Infrastructure\Http\ReceiverAddress;
use Phil\StandardWebhooksBundle\Infrastructure\Http\VerifiedWebhookResolver;
use Phil\StandardWebhooksBundle\Infrastructure\Http\WebhookSender;
use Phil\StandardWebhooksBundle\Infrastructure\Keys\CachedSigningKeySource;
use Phil\StandardWebhooksBundle\Infrastructure\Keys\KeyRingSigningKeys;
use Phil\StandardWebhooksBundle\Infrastructure\Keys\SymfonySecretSigningKeys;
use Phil\StandardWebhooksBundle\Infrastructure\Messenger\PurgeProcessedWebhooksHandler;
use Phil\StandardWebhooksBundle\Infrastructure\Messenger\RetryAfterSendWebhookHandler;
use Phil\StandardWebhooksBundle\Infrastructure\Scheduler\ProcessedWebhooksSchedule;
use Phil\StandardWebhooksBundle\Infrastructure\Webhook\GuardedWebhookTransport;
use Phil\StandardWebhooksBundle\Infrastructure\Webhook\StandardWebhooksRequestSigner;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Kernel\AbstractBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\Configurator\ServicesConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Component\Webhook\Server\TransportInterface;

/**
 * Standard Webhooks in a Symfony application, on `phil/standard-webhooks`: the keys it signs and verifies with, from
 * its configuration, or the signing keys from a secret of Symfony's vault or a remote store of its own; the receiver,
 * and the `VerifiedWebhook` controller argument; a sender over Symfony's HTTP client, or the Webhook component's
 * `webhook.transport` signed by the bundle; the processed ids in a table of a Doctrine connection, forgotten after
 * `processed_retention` by the daily schedule `phil_standard_webhooks` when `symfony/scheduler` is installed; and a
 * command that generates keys.
 *
 * Keys are read when first used, not when the container is built, so that they can come from environment variables;
 * the verification keys by the first request with a `VerifiedWebhook` argument only. Deliveries go to `https` URLs
 * outside private networks unless the configuration allows otherwise.
 */
final class PhilStandardWebhooksBundle extends AbstractBundle
{
    /**
     * The configuration of symfony/webhook, also given under `framework.webhook`.
     */
    private const string WEBHOOK_EXTENSION = 'webhook';

    /**
     * The configuration of symfony/scheduler, also given under `framework.scheduler`.
     */
    private const string SCHEDULER_EXTENSION = 'scheduler';

    /**
     * The configuration of phil/secrets-rotation-bundle, whose key rings `signing_key_ring` reads.
     */
    private const string SECRETS_ROTATION_EXTENSION = 'phil_secrets_rotation';

    #[Override]
    protected string $extensionAlias = 'phil_standard_webhooks';

    #[Override]
    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->arrayNode('signing_keys')
                    ->info('The keys this application signs with, "whsk_" or "whsec_": the first is the current one, the others sign beside it during a rotation.')
                    ->scalarPrototype()->end()
                    ->defaultValue([])
                ->end()
                ->scalarNode('signing_key_source')
                    ->info("The id of a service of the application's own, a SigningKeySource, that reads the signing keys from a remote store in place of signing_keys; null signs with signing_keys.")
                    ->defaultNull()
                    ->validate()
                        ->ifTrue(static fn (mixed $source): bool => null !== $source && (!\is_string($source) || '' === $source))
                        ->thenInvalid('The signing_key_source is the id of a service, or null to sign with signing_keys: %s.')
                    ->end()
                ->end()
                ->scalarNode('signing_key_secret')
                    ->info("The name of a secret of Symfony's vault (framework.secrets) that holds the signing keys in place of signing_keys, separated by spaces or line breaks, the current one first; null signs with signing_keys.")
                    ->defaultNull()
                    ->validate()
                        ->ifTrue(static fn (mixed $secret): bool => null !== $secret && (!\is_string($secret) || 1 !== preg_match('/^\w+$/D', $secret)))
                        ->thenInvalid('The signing_key_secret is the name of a secret, letters, digits and "_", or null to sign with signing_keys: %s.')
                    ->end()
                ->end()
                ->scalarNode('signing_key_ring')
                    ->info('The name of a secret of phil/secrets-rotation-bundle whose key ring holds the signing keys in place of signing_keys: each material a v1 HMAC secret, the current one first; null signs with signing_keys.')
                    ->defaultNull()
                    ->validate()
                        ->ifTrue(static fn (mixed $secret): bool => null !== $secret && (!\is_string($secret) || '' === $secret))
                        ->thenInvalid('The signing_key_ring is the name of a secret of phil/secrets-rotation-bundle, or null to sign with signing_keys: %s.')
                    ->end()
                    ->validate()
                        ->ifTrue(static fn (mixed $secret): bool => null !== $secret && !class_exists(KeyRings::class))
                        ->thenInvalid('Signing with a key ring needs phil/secrets-rotation-bundle: install it, or set signing_key_ring to null: %s.')
                    ->end()
                ->end()
                ->integerNode('signing_key_lifetime')
                    ->info('How many seconds the keys of signing_key_source, signing_key_secret or signing_key_ring are kept in memory before the store is asked again.')
                    ->min(1)
                    ->defaultValue(300)
                ->end()
                ->integerNode('signing_key_grace')
                    ->info('How many seconds past their lifetime the last keys of signing_key_source, signing_key_secret or signing_key_ring keep signing while the store fails; past them, a delivery fails with a retryable DeliveryFailed. 0 fails at once.')
                    ->min(0)
                    ->defaultValue(900)
                ->end()
                ->arrayNode('verification_keys')
                    ->info('The keys deliveries are verified with, "whpk_" or "whsec_"; a VerificationKeyProvider service of the application\'s own replaces them.')
                    ->scalarPrototype()->end()
                    ->defaultValue([])
                ->end()
                ->integerNode('tolerance')
                    ->info("How many seconds a delivery's timestamp may be from the clock.")
                    ->min(1)
                    ->defaultValue(300)
                ->end()
                ->scalarNode('audience')
                    ->info('This receiver\'s name, which an envelope\'s "audience" must give; null accepts any.')
                    ->defaultNull()
                    ->validate()
                        ->ifTrue(static fn (mixed $audience): bool => '' === $audience)
                        ->thenInvalid('The audience is a name, or null to accept any: %s.')
                    ->end()
                ->end()
                ->integerNode('max_body_bytes')
                    ->info('The largest body of a delivery, in bytes, read before it is verified; a larger one is answered 413 unread. 1 MiB by default.')
                    ->min(1)
                    ->defaultValue(VerifiedWebhookResolver::MAX_BODY_BYTES)
                ->end()
                ->scalarNode('receiver')
                    ->info('The name of the configured receiver, which keys its processed ids apart from those of the other receivers, one per sender, that share the table: 1 to 64 letters, digits, "_", "." or "-".')
                    ->defaultValue(ProcessedWebhookTable::DEFAULT_RECEIVER)
                    ->validate()
                        ->ifTrue(static fn (mixed $receiver): bool => !\is_string($receiver) || 1 !== preg_match(ProcessedWebhookTable::RECEIVER_PATTERN, $receiver))
                        ->thenInvalid('The receiver is a name of 1 to 64 letters, digits, "_", "." or "-": %s.')
                    ->end()
                ->end()
                ->scalarNode('connection')
                    ->info('The Doctrine connection that keeps the processed ids; null keeps them elsewhere.')
                    ->defaultValue('default')
                ->end()
                ->scalarNode('processed_retention')
                    ->info("How long a processed id is kept, an ISO 8601 duration: at least twice the tolerance, and longer than the senders' whole retry schedule. The daily schedule phil_standard_webhooks forgets the older ones.")
                    ->defaultValue(ProcessedRetention::DEFAULT)
                    ->validate()
                        ->ifTrue(static fn (mixed $retention): bool => !\is_string($retention))
                        ->thenInvalid('The processed_retention is an ISO 8601 duration, such as "P7D": %s.')
                    ->end()
                ->end()
                ->booleanNode('allow_private_networks')
                    ->info('Whether deliveries may go to a loopback, private, link-local or reserved address; false guards against server-side request forgery.')
                    ->defaultFalse()
                ->end()
                ->booleanNode('allow_plain_http')
                    ->info('Whether deliveries may go to an http URL; false sends to https only.')
                    ->defaultFalse()
                ->end()
                ->booleanNode('allow_localhost')
                    ->info('Whether deliveries may go to localhost or under .localhost, with allow_private_networks: true in development and tests only.')
                    ->defaultFalse()
                ->end()
                ->arrayNode('allowed_ports')
                    ->info('The ports deliveries may go to, 1 to 16; a list given replaces the default one. localhost, when allowed, keeps any port.')
                    ->performNoDeepMerging()
                    ->requiresAtLeastOneElement()
                    ->integerPrototype()->min(1)->max(65_535)->end()
                    ->defaultValue(ReceiverAddress::DEFAULT_PORTS)
                    ->validate()
                        ->ifTrue(static fn (array $ports): bool => \count($ports) > 16 || array_unique($ports, \SORT_REGULAR) !== $ports)
                        ->thenInvalid('The allowed_ports are 16 ports at most, each listed once: %s.')
                    ->end()
                ->end()
                ->booleanNode('webhook_transport')
                    ->info("Whether the webhook.transport service of symfony/webhook signs per Standard Webhooks with signing_keys, and sends where WebhookSender sends, under the same allow_* and allowed_ports options; true also sets the component's signature_format to standard and, without allow_private_networks, enables its no_private_network, unless the application sets its own.")
                    ->defaultFalse()
                    ->validate()
                        ->ifTrue(static fn (mixed $enabled): bool => true === $enabled && !interface_exists(TransportInterface::class))
                        ->thenInvalid('Signing the deliveries of webhook.transport needs symfony/webhook: install it, or set webhook_transport to false.')
                    ->end()
                ->end()
            ->end()
            ->validate()
                ->always($this->retentionOutlastsTheTolerance(...))
            ->end()
            ->validate()
                ->ifTrue(static fn (array $config): bool => \count(array_filter([[] !== $config['signing_keys'], null !== $config['signing_key_source'], null !== $config['signing_key_secret'], null !== $config['signing_key_ring']])) > 1)
                ->thenInvalid('The signing keys come from one of signing_keys, signing_key_source, signing_key_secret and signing_key_ring, not from several.')
            ->end();
    }

    /**
     * Without DoctrineBundle, the processed ids are kept elsewhere: the application's own repository.
     *
     * With `webhook_transport: true`, the Webhook component emits the Standard Webhooks format: the event's name in
     * the body, under the `type` a receiver requires and the signature covers, rather than in a `Webhook-Event` header
     * the signature does not cover. Unless `allow_private_networks: true`, the component's `no_private_network` is
     * enabled too, so that the HTTP client of `webhook.transport` refuses a host that resolves to a loopback, private,
     * link-local or reserved address. Both settings are prepended, so that the application's own `signature_format`
     * and `no_private_network` win.
     *
     * With the Scheduler, the schedule `phil_standard_webhooks` is stateful and sends only the last missed run after
     * a stop; the application's own `scheduler.schedules` passes over these defaults.
     *
     * A `signing_key_ring` is checked here, where the other bundles' extensions are known: the key ring service comes
     * from phil/secrets-rotation-bundle, which the application registers.
     *
     * @throws InvalidArgumentException when a key ring is named and phil/secrets-rotation-bundle is not registered
     */
    #[Override]
    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $keyRing = $this->lastConfigured($builder, 'signing_key_ring');

        if (\is_string($keyRing) && !$builder->hasExtension(self::SECRETS_ROTATION_EXTENSION)) {
            throw new InvalidArgumentException(\sprintf('phil_standard_webhooks.signing_key_ring reads the key ring of the secret "%s": register PhilSecretsRotationBundle and declare the secret under phil_secrets_rotation.secrets.', $keyRing));
        }

        if ($builder->hasExtension(self::SCHEDULER_EXTENSION)) {
            $builder->prependExtensionConfig(self::SCHEDULER_EXTENSION, ['schedules' => [ProcessedWebhooksSchedule::NAME => ['stateful' => true, 'process_only_last_missed_run' => true]]]);
        }

        if (!$builder->hasExtension('doctrine')) {
            $builder->prependExtensionConfig('phil_standard_webhooks', ['connection' => null]);
        }

        if (!$builder->hasExtension(self::WEBHOOK_EXTENSION) || true !== $this->lastConfigured($builder, 'webhook_transport')) {
            return;
        }

        $builder->prependExtensionConfig(self::WEBHOOK_EXTENSION, ['signature_format' => 'standard']);

        if (true !== $this->lastConfigured($builder, 'allow_private_networks')) {
            $builder->prependExtensionConfig(self::WEBHOOK_EXTENSION, ['no_private_network' => ['enabled' => true]]);
        }
    }

    /**
     * @param array<array-key, mixed> $config
     */
    #[Override]
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $services = $container->services();
        $clock = new Reference('clock');

        $services->set(Library::SIGNER);
        $services->set(Library::VERIFIER);
        $services->set('phil_standard_webhooks.tolerance', Library::TOLERANCE)
            ->factory([Library::TOLERANCE, 'ofSeconds'])
            ->args([$config['tolerance']]);
        $services->set(SigningKeys::class)
            ->factory([SigningKeys::class, 'fromStrings'])
            ->args([$config['signing_keys']]);
        $this->signingKeySource($config, $services, $clock);
        $services->set(Library::FIXED_KEYS)
            ->factory([Library::FIXED_KEYS, 'fromStrings'])
            ->args([$config['verification_keys']]);
        $services->alias(Library::VERIFICATION_KEY_PROVIDER, Library::FIXED_KEYS);
        $services->set(Library::RECEIVER)
            ->args([new Reference(Library::VERIFICATION_KEY_PROVIDER), new Reference('phil_standard_webhooks.tolerance'), $config['audience'], new Reference(Library::VERIFIER)])
            ->public();
        // Before the resolvers that would give a `VerifiedWebhook` argument another value: the request attribute of
        // the same name, the entity Doctrine would look up.
        $services->set(VerifiedWebhookResolver::class)
            // The reporter is defined by phil/rate-limit-bundle when it is installed and its channel of abuse is on.
            ->args([new ServiceClosureArgument(new Reference(Library::RECEIVER)), $clock, $config['max_body_bytes'], new Reference(AbuseReporter::class, ContainerInterface::NULL_ON_INVALID_REFERENCE)])
            ->tag('controller.argument_value_resolver', ['name' => 'phil_standard_webhooks', 'before' => ['argument_resolver.request_attribute', 'doctrine.orm.entity_value_resolver']]);
        $services->set(WebhookSender::class)
            ->args([new Reference('http_client', ContainerInterface::NULL_ON_INVALID_REFERENCE), new Reference(Library::SIGNER), new Reference(SigningKeySource::class), $clock])
            ->arg('$allowPrivateNetworks', $config['allow_private_networks'])
            ->arg('$allowPlainHttp', $config['allow_plain_http'])
            ->arg('$allowLocalhost', $config['allow_localhost'])
            ->arg('$allowedPorts', $config['allowed_ports'])
            ->arg('$logger', new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE))
            ->public();

        if (true === $config['webhook_transport']) {
            $this->decorateWebhookTransport($config, $services, $clock);
        }

        if (class_exists(Command::class)) {
            $services->set(GenerateKeyCommand::class)->tag('console.command');
        }

        if (\is_string($config['connection'])) {
            $connection = new Reference(\sprintf('doctrine.dbal.%s_connection', $config['connection']));
            $services->set(DbalProcessedWebhooks::class)->args([$connection, $config['receiver']]);
            $services->alias(Library::PROCESSED_WEBHOOKS, DbalProcessedWebhooks::class)->public();
            $services->set(ProcessedWebhookSchemaListener::class)
                ->args([$connection])
                ->tag('doctrine.event_listener', ['event' => 'postGenerateSchema', 'connection' => $config['connection']]);

            if (interface_exists(ScheduleProviderInterface::class)) {
                $this->schedulePurge($config, $services, $clock);
            }
        }
    }

    /**
     * The configured keys, or a store — the application's own source, a secret of Symfony's vault, or a key ring of
     * phil/secrets-rotation-bundle — behind a memory of `signing_key_lifetime` seconds that stands in for it
     * `signing_key_grace` seconds more when it fails.
     *
     * @param array<array-key, mixed> $config
     */
    private function signingKeySource(array $config, ServicesConfigurator $services, Reference $clock): void
    {
        if (\is_string($config['signing_key_ring'])) {
            $services->set(KeyRingSigningKeys::class)
                ->args([new Reference(KeyRings::class), $config['signing_key_ring']]);
            $store = KeyRingSigningKeys::class;
        } elseif (\is_string($config['signing_key_secret'])) {
            $services->set(SymfonySecretSigningKeys::class)
                ->args([new Reference('secrets.vault'), $config['signing_key_secret'], new Reference('secrets.local_vault', ContainerInterface::NULL_ON_INVALID_REFERENCE)]);
            $store = SymfonySecretSigningKeys::class;
        } elseif (\is_string($config['signing_key_source'])) {
            $store = $config['signing_key_source'];
        } else {
            $services->alias(SigningKeySource::class, SigningKeys::class);

            return;
        }

        $services->set(CachedSigningKeySource::class)
            ->args([new Reference($store), $clock, $config['signing_key_lifetime'], $config['signing_key_grace']]);
        $services->alias(SigningKeySource::class, CachedSigningKeySource::class);
    }

    /**
     * The retention checked against the tolerance, at build time: a refusal names both.
     *
     * @param array{processed_retention: string, tolerance: int} $config
     *
     * @return array{processed_retention: string, tolerance: int}
     *
     * @throws InvalidArgumentException when the retention is not a duration, or shorter than twice the tolerance
     */
    private function retentionOutlastsTheTolerance(array $config): array
    {
        ProcessedRetention::of($config['processed_retention'], $config['tolerance']);

        return $config;
    }

    /**
     * The daily purge of the ids older than `processed_retention`: the schedule `phil_standard_webhooks` sends
     * `PurgeProcessedWebhooks`, which carries nothing, to its handler.
     *
     * @param array<array-key, mixed> $config
     */
    private function schedulePurge(array $config, ServicesConfigurator $services, Reference $clock): void
    {
        $services->set(ProcessedRetention::class)
            ->factory([ProcessedRetention::class, 'of'])
            ->args([$config['processed_retention'], $config['tolerance']]);
        $services->set(PurgeProcessedWebhooksHandler::class)
            ->args([new Reference(DbalProcessedWebhooks::class), new Reference(ProcessedRetention::class), $clock])
            ->tag('messenger.message_handler', ['handles' => PurgeProcessedWebhooks::class]);
        $services->set(ProcessedWebhooksSchedule::class)
            ->tag('scheduler.schedule_provider', ['name' => ProcessedWebhooksSchedule::NAME]);
    }

    /**
     * The last value the application's configurations give the option, before they are merged; null when none does.
     */
    private function lastConfigured(ContainerBuilder $builder, string $option): mixed
    {
        $value = null;
        foreach ($builder->getExtensionConfig($this->extensionAlias) as $config) {
            if (\is_array($config) && \array_key_exists($option, $config)) {
                $value = $config[$option];
            }
        }

        return $value;
    }

    /**
     * The Webhook component's own services, decorated rather than replaced: its signer gives way to the bundle's, and
     * its transport, closest to the HTTP client, refuses the URLs `WebhookSender` refuses; the component's recording
     * of the deliveries for tests stays outside, so that a test sees every webhook sent. With Messenger, its message
     * handler hands the retries the `Retry-After` of a receiver. The private networks are the
     * component's own guard, enabled by {@see self::prependExtension()}.
     *
     * @param array<array-key, mixed> $config
     */
    private function decorateWebhookTransport(array $config, ServicesConfigurator $services, Reference $clock): void
    {
        $services->set(StandardWebhooksRequestSigner::class)
            ->decorate('webhook.signer')
            ->args([new Reference(Library::SIGNER), new Reference(SigningKeySource::class), $clock]);
        $services->set(GuardedWebhookTransport::class)
            ->decorate('webhook.transport')
            ->tag('container.decoration_order', ['within' => 'webhook.transport.traceable'])
            ->args([new Reference('.inner')])
            ->arg('$allowPlainHttp', $config['allow_plain_http'])
            ->arg('$allowLocalhost', $config['allow_localhost'])
            ->arg('$allowedPorts', $config['allowed_ports'])
            ->arg('$clock', $clock)
            ->arg('$logger', new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE));

        if (class_exists(RecoverableMessageHandlingException::class)) {
            $services->set(RetryAfterSendWebhookHandler::class)
                ->decorate('webhook.messenger.send_handler')
                ->args([new Reference('.inner')]);
        }
    }
}
