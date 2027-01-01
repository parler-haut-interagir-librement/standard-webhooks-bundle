<?php

declare(strict_types=1);

namespace Phil\StandardWebhooksBundle\Tests\Unit;

use Doctrine\Bundle\DoctrineBundle\DependencyInjection\DoctrineExtension;
use InvalidArgumentException;
use Phil\RateLimitBundle\Application\AbuseReporter;
use Phil\SecretsRotationBundle\Application\KeyRings;
use Phil\SecretsRotationBundle\PhilSecretsRotationBundle;
use Phil\StandardWebhooks\FixedKeys;
use Phil\StandardWebhooks\ProcessedWebhookRepository;
use Phil\StandardWebhooks\Signer;
use Phil\StandardWebhooks\Tolerance;
use Phil\StandardWebhooks\VerificationKeyProvider;
use Phil\StandardWebhooks\Verifier;
use Phil\StandardWebhooks\WebhookReceiver;
use Phil\StandardWebhooksBundle\Application\ProcessedRetention;
use Phil\StandardWebhooksBundle\Application\PurgeProcessedWebhooks;
use Phil\StandardWebhooksBundle\Application\SigningKeys;
use Phil\StandardWebhooksBundle\Application\SigningKeySource;
use Phil\StandardWebhooksBundle\Infrastructure\Console\GenerateKeyCommand;
use Phil\StandardWebhooksBundle\Infrastructure\Doctrine\DbalProcessedWebhooks;
use Phil\StandardWebhooksBundle\Infrastructure\Doctrine\ProcessedWebhookSchemaListener;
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
use Phil\StandardWebhooksBundle\PhilStandardWebhooksBundle;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Extension\ExtensionInterface;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Webhook\Server\TransportInterface;
use Symfony\Component\Webhook\WebhookBundle;

#[CoversClass(PhilStandardWebhooksBundle::class)]
final class PhilStandardWebhooksBundleTest extends TestCase
{
    public function testTheServicesFollowTheConfiguration(): void
    {
        $container = $this->load([['signing_keys' => ['whsk_a', 'whsec_b'], 'verification_keys' => ['whpk_c'], 'tolerance' => 120, 'audience' => 'receiver-1', 'max_body_bytes' => 4096, 'receiver' => 'partner.v2', 'connection' => 'webhooks', 'allow_private_networks' => true, 'allow_plain_http' => true, 'allow_localhost' => true, 'processed_retention' => 'PT4M']]);

        self::assertSame('phil_standard_webhooks', $this->extension()->getAlias());
        self::assertSame(['service_container', Signer::class, Verifier::class, 'phil_standard_webhooks.tolerance', SigningKeys::class, FixedKeys::class, WebhookReceiver::class, VerifiedWebhookResolver::class, WebhookSender::class, GenerateKeyCommand::class, DbalProcessedWebhooks::class, ProcessedWebhookSchemaListener::class, ProcessedRetention::class, PurgeProcessedWebhooksHandler::class, ProcessedWebhooksSchedule::class], array_keys($container->getDefinitions()));
        self::assertSame([[Tolerance::class, 'ofSeconds'], [120]], [$container->getDefinition('phil_standard_webhooks.tolerance')->getFactory(), $container->getDefinition('phil_standard_webhooks.tolerance')->getArguments()]);
        self::assertSame([[SigningKeys::class, 'fromStrings'], [['whsk_a', 'whsec_b']]], [$container->getDefinition(SigningKeys::class)->getFactory(), $container->getDefinition(SigningKeys::class)->getArguments()]);
        self::assertSame([[FixedKeys::class, 'fromStrings'], [['whpk_c']]], [$container->getDefinition(FixedKeys::class)->getFactory(), $container->getDefinition(FixedKeys::class)->getArguments()]);
        self::assertSame(FixedKeys::class, (string) $container->getAlias(VerificationKeyProvider::class));
        self::assertEquals([new Reference(VerificationKeyProvider::class), new Reference('phil_standard_webhooks.tolerance'), 'receiver-1', new Reference(Verifier::class)], $container->getDefinition(WebhookReceiver::class)->getArguments());
        self::assertTrue($container->getDefinition(WebhookReceiver::class)->isPublic());

        $clock = new Reference('clock');
        self::assertEquals([new ServiceClosureArgument(new Reference(WebhookReceiver::class)), $clock, 4096, new Reference(AbuseReporter::class, ContainerInterface::NULL_ON_INVALID_REFERENCE)], $container->getDefinition(VerifiedWebhookResolver::class)->getArguments());
        self::assertSame([['name' => 'phil_standard_webhooks', 'before' => ['argument_resolver.request_attribute', 'doctrine.orm.entity_value_resolver']]], $container->getDefinition(VerifiedWebhookResolver::class)->getTag('controller.argument_value_resolver'));
        self::assertEquals([new Reference('http_client', ContainerInterface::NULL_ON_INVALID_REFERENCE), new Reference(Signer::class), new Reference(SigningKeySource::class), $clock, '$allowPrivateNetworks' => true, '$allowPlainHttp' => true, '$allowLocalhost' => true, '$allowedPorts' => [80, 443], '$logger' => new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE)], $container->getDefinition(WebhookSender::class)->getArguments());
        self::assertTrue($container->getDefinition(WebhookSender::class)->isPublic());
        self::assertTrue($container->getDefinition(GenerateKeyCommand::class)->hasTag('console.command'));

        $connection = new Reference('doctrine.dbal.webhooks_connection');
        self::assertEquals([$connection, 'partner.v2'], $container->getDefinition(DbalProcessedWebhooks::class)->getArguments());
        self::assertSame(DbalProcessedWebhooks::class, (string) $container->getAlias(ProcessedWebhookRepository::class));
        self::assertTrue($container->getAlias(ProcessedWebhookRepository::class)->isPublic());
        self::assertEquals([$connection], $container->getDefinition(ProcessedWebhookSchemaListener::class)->getArguments());
        self::assertSame([['event' => 'postGenerateSchema', 'connection' => 'webhooks']], $container->getDefinition(ProcessedWebhookSchemaListener::class)->getTag('doctrine.event_listener'));

        self::assertSame([[ProcessedRetention::class, 'of'], ['PT4M', 120]], [$container->getDefinition(ProcessedRetention::class)->getFactory(), $container->getDefinition(ProcessedRetention::class)->getArguments()]);
        self::assertEquals([new Reference(DbalProcessedWebhooks::class), new Reference(ProcessedRetention::class), $clock], $container->getDefinition(PurgeProcessedWebhooksHandler::class)->getArguments());
        self::assertSame([['handles' => PurgeProcessedWebhooks::class]], $container->getDefinition(PurgeProcessedWebhooksHandler::class)->getTag('messenger.message_handler'));
        self::assertSame([['name' => 'phil_standard_webhooks']], $container->getDefinition(ProcessedWebhooksSchedule::class)->getTag('scheduler.schedule_provider'));
    }

    public function testTheDefaults(): void
    {
        $container = $this->load([]);

        self::assertSame([300], $container->getDefinition('phil_standard_webhooks.tolerance')->getArguments());
        self::assertSame([[]], $container->getDefinition(SigningKeys::class)->getArguments());
        self::assertSame(SigningKeys::class, (string) $container->getAlias(SigningKeySource::class), 'The deliveries are signed with signing_keys by default.');
        self::assertFalse($container->hasDefinition(CachedSigningKeySource::class));
        self::assertSame(SigningKeys::class, (string) $this->load([['signing_key_source' => null]])->getAlias(SigningKeySource::class));
        self::assertSame(SigningKeys::class, (string) $this->load([['signing_key_secret' => null]])->getAlias(SigningKeySource::class));
        self::assertFalse($container->hasDefinition(SymfonySecretSigningKeys::class));
        self::assertSame([[]], $container->getDefinition(FixedKeys::class)->getArguments());
        self::assertNull($container->getDefinition(WebhookReceiver::class)->getArgument(2));
        self::assertSame([false, false, false], [$container->getDefinition(WebhookSender::class)->getArgument('$allowPrivateNetworks'), $container->getDefinition(WebhookSender::class)->getArgument('$allowPlainHttp'), $container->getDefinition(WebhookSender::class)->getArgument('$allowLocalhost')], 'Deliveries go to https URLs outside private networks and localhost by default.');
        self::assertEquals([new Reference('doctrine.dbal.default_connection'), 'default'], $container->getDefinition(DbalProcessedWebhooks::class)->getArguments());
        self::assertSame(1_048_576, $container->getDefinition(VerifiedWebhookResolver::class)->getArgument(2), 'A body is read up to 1 MiB by default.');
        self::assertSame(['P7D', 300], $container->getDefinition(ProcessedRetention::class)->getArguments(), 'The processed ids are kept a week by default.');
        self::assertFalse($this->load([['connection' => null]])->hasDefinition(PurgeProcessedWebhooksHandler::class), 'Without the table, the application purges its own repository.');
        self::assertFalse($this->load([['connection' => null]])->hasDefinition(ProcessedWebhooksSchedule::class));
        self::assertFalse($this->load([['connection' => null]])->hasDefinition(ProcessedRetention::class));
        self::assertFalse($this->load([['connection' => null]])->hasDefinition(DbalProcessedWebhooks::class));
        self::assertFalse($this->load([['connection' => null]])->hasAlias(ProcessedWebhookRepository::class));
        self::assertFalse($this->load([['connection' => null]])->hasDefinition(ProcessedWebhookSchemaListener::class));
    }

    public function testTheAllowedPortsOfTheLastFileReplaceTheOthers(): void
    {
        $container = $this->load([['webhook_transport' => true, 'allowed_ports' => [443, 8443]], ['allowed_ports' => [1, 65_535]]]);

        self::assertSame([1, 65_535], $container->getDefinition(WebhookSender::class)->getArgument('$allowedPorts'));
        self::assertSame([1, 65_535], $container->getDefinition(GuardedWebhookTransport::class)->getArgument('$allowedPorts'));
        self::assertSame(range(1, 16), $this->load([['allowed_ports' => range(1, 16)]])->getDefinition(WebhookSender::class)->getArgument('$allowedPorts'));
    }

    /**
     * @return iterable<string, array{list<int>}>
     */
    public static function refusedPorts(): iterable
    {
        yield 'none' => [[]];
        yield 'port 0' => [[0]];
        yield 'a port past the last one' => [[65_536]];
        yield 'a port listed twice' => [[443, 8443, 443]];
        yield 'more than sixteen' => [range(1, 17)];
    }

    /**
     * @param list<int> $ports
     */
    #[DataProvider('refusedPorts')]
    public function testAMalformedListOfPortsIsRefused(array $ports): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessageIsOrContains('phil_standard_webhooks.allowed_ports');
        $this->load([['allowed_ports' => $ports]]);
    }

    public function testWithoutDoctrineTheIdsAreKeptElsewhere(): void
    {
        $extension = $this->extension();
        self::assertInstanceOf(PrependExtensionInterface::class, $extension);

        $without = new ContainerBuilder();
        $without->registerExtension($extension);

        $extension->prepend($without);
        self::assertSame([['connection' => null]], $without->getExtensionConfig('phil_standard_webhooks'));

        $with = new ContainerBuilder();
        $with->registerExtension(new DoctrineExtension());
        $with->registerExtension($extension);

        $extension->prepend($with);
        self::assertSame([], $with->getExtensionConfig('phil_standard_webhooks'));
    }

    /**
     * The Webhook component emits the Standard Webhooks format, and refuses private networks unless the last
     * `allow_private_networks` given is `true`, when the last `webhook_transport` given is `true`; prepended, the
     * settings come before the application's own.
     */
    public function testTheWebhookTransportPrependsTheStandardSignatureFormatAndTheGuard(): void
    {
        $standard = [['signature_format' => 'standard']];
        $guarded = [['no_private_network' => ['enabled' => true]], ...$standard];

        foreach ([
            [[['webhook_transport' => true]], $guarded],
            [[['webhook_transport' => false], ['audience' => 'a'], ['webhook_transport' => true]], $guarded],
            [[['webhook_transport' => true], ['webhook_transport' => false]], []],
            [[['webhook_transport' => true], ['audience' => 'a']], $guarded],
            [[['webhook_transport' => 'true']], []],
            [[['audience' => 'a']], []],
            [[], []],
            [[['webhook_transport' => true, 'allow_private_networks' => true]], $standard],
            [[['allow_private_networks' => true], ['webhook_transport' => true]], $standard],
            [[['webhook_transport' => true, 'allow_private_networks' => true], ['allow_private_networks' => false]], $guarded],
            [[['webhook_transport' => true, 'allow_private_networks' => false]], $guarded],
            [[['webhook_transport' => true, 'allow_private_networks' => 'true']], $guarded],
            [[['webhook_transport' => true, 'allow_private_networks' => true], ['audience' => 'a']], $standard],
        ] as $i => [$configs, $expected]) {
            $container = $this->prependWith($configs, [['signature_format' => 'legacy']]);
            self::assertSame([...$expected, ['signature_format' => 'legacy']], $container->getExtensionConfig('webhook'), 'Case '.$i);
        }

        $extension = $this->extension();
        self::assertInstanceOf(PrependExtensionInterface::class, $extension);
        $withoutComponent = new ContainerBuilder();
        $withoutComponent->registerExtension($extension);
        $withoutComponent->loadFromExtension('phil_standard_webhooks', ['webhook_transport' => true]);

        $extension->prepend($withoutComponent);
        self::assertSame([], $withoutComponent->getExtensionConfig('webhook'));
    }

    public function testARemoteSourceGivesTheSigningKeys(): void
    {
        $container = $this->load([['signing_key_source' => 'app.vault_signing_keys', 'signing_key_lifetime' => 60]]);

        self::assertSame(CachedSigningKeySource::class, (string) $container->getAlias(SigningKeySource::class));
        self::assertEquals([new Reference('app.vault_signing_keys'), new Reference('clock'), 60, 900], $container->getDefinition(CachedSigningKeySource::class)->getArguments());
        self::assertSame(300, $this->load([['signing_key_source' => 'app.vault_signing_keys']])->getDefinition(CachedSigningKeySource::class)->getArgument(2), 'The keys of the source are kept five minutes by default.');
        self::assertFalse($container->hasDefinition(SymfonySecretSigningKeys::class));
    }

    public function testTheLastKeysOfTheStoreStandInForItDuringTheGrace(): void
    {
        self::assertSame(900, $this->load([['signing_key_source' => 'app.vault_signing_keys']])->getDefinition(CachedSigningKeySource::class)->getArgument(3), 'The last keys stand in for a failing store fifteen minutes by default.');
        self::assertSame(0, $this->load([['signing_key_source' => 'app.vault_signing_keys', 'signing_key_grace' => 0]])->getDefinition(CachedSigningKeySource::class)->getArgument(3), 'No grace fails at once.');
    }

    public function testASecretOfTheVaultGivesTheSigningKeys(): void
    {
        $container = $this->load([['signing_key_secret' => 'WEBHOOK_SIGNING_KEYS', 'signing_key_lifetime' => 60, 'signing_key_grace' => 120]]);

        self::assertSame(CachedSigningKeySource::class, (string) $container->getAlias(SigningKeySource::class));
        self::assertEquals([new Reference(SymfonySecretSigningKeys::class), new Reference('clock'), 60, 120], $container->getDefinition(CachedSigningKeySource::class)->getArguments());
        self::assertEquals([new Reference('secrets.vault'), 'WEBHOOK_SIGNING_KEYS', new Reference('secrets.local_vault', ContainerInterface::NULL_ON_INVALID_REFERENCE)], $container->getDefinition(SymfonySecretSigningKeys::class)->getArguments());
    }

    public function testAKeyRingOfSecretsRotationGivesTheSigningKeys(): void
    {
        $container = new ContainerBuilder();
        $secretsRotation = new PhilSecretsRotationBundle()->getContainerExtension();
        self::assertNotNull($secretsRotation);
        $container->registerExtension($secretsRotation);
        $this->extension()->load([['signing_key_ring' => 'webhooks', 'signing_key_lifetime' => 60, 'signing_key_grace' => 120]], $container);

        self::assertSame(CachedSigningKeySource::class, (string) $container->getAlias(SigningKeySource::class));
        self::assertEquals([new Reference(KeyRingSigningKeys::class), new Reference('clock'), 60, 120], $container->getDefinition(CachedSigningKeySource::class)->getArguments());
        self::assertEquals([new Reference(KeyRings::class), 'webhooks'], $container->getDefinition(KeyRingSigningKeys::class)->getArguments());
    }

    public function testAKeyRingWithoutSecretsRotationIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('phil_standard_webhooks.signing_key_ring reads the key ring of the secret "webhooks": register PhilSecretsRotationBundle and declare the secret under phil_secrets_rotation.secrets.');

        $extension = $this->extension();
        self::assertInstanceOf(PrependExtensionInterface::class, $extension);
        $container = new ContainerBuilder();
        $container->registerExtension($extension);
        $container->loadFromExtension('phil_standard_webhooks', ['signing_key_ring' => 'webhooks']);

        $extension->prepend($container);
    }

    public function testAKeyRingIsAcceptedWithSecretsRotation(): void
    {
        $extension = $this->extension();
        self::assertInstanceOf(PrependExtensionInterface::class, $extension);
        $secretsRotation = new PhilSecretsRotationBundle()->getContainerExtension();
        self::assertNotNull($secretsRotation);
        $container = new ContainerBuilder();
        $container->registerExtension($secretsRotation);
        $container->registerExtension($extension);
        $container->loadFromExtension('phil_standard_webhooks', ['signing_key_ring' => 'webhooks']);

        $extension->prepend($container);

        self::assertSame([['connection' => null], ['signing_key_ring' => 'webhooks']], $container->getExtensionConfig('phil_standard_webhooks'));
    }

    public function testARefusedConfiguration(): void
    {
        foreach ([[['signing_key_source' => ''], 'The signing_key_source is the id of a service'], [['signing_key_source' => 12], 'The signing_key_source is the id of a service'], [['signing_key_lifetime' => 0], 'Should be greater than or equal to 1'], [['signing_key_source' => 'app.vault_signing_keys', 'signing_keys' => ['whsk_a']], 'The signing keys come from one of signing_keys, signing_key_source, signing_key_secret and signing_key_ring, not from several'], [['signing_key_ring' => 'webhooks', 'signing_key_secret' => 'WEBHOOK_SIGNING_KEYS'], 'not from several'], [['signing_key_ring' => ''], 'The signing_key_ring is the name of a secret'], [['signing_key_ring' => 12], 'The signing_key_ring is the name of a secret'], [['signing_key_secret' => 'WEBHOOK_SIGNING_KEYS', 'signing_keys' => ['whsk_a']], 'not from several'], [['signing_key_secret' => 'WEBHOOK_SIGNING_KEYS', 'signing_key_source' => 'app.vault_signing_keys'], 'not from several'], [['signing_key_secret' => ''], 'The signing_key_secret is the name of a secret'], [['signing_key_secret' => 'WEBHOOK-KEYS'], 'The signing_key_secret is the name of a secret'], [['signing_key_secret' => "KEYS\n"], 'The signing_key_secret is the name of a secret'], [['signing_key_secret' => 12], 'The signing_key_secret is the name of a secret'], [['signing_key_grace' => -1], 'Should be greater than or equal to 0'], [['audience' => ''], 'The audience is a name, or null to accept any'], [['tolerance' => 0], 'Should be greater than or equal to 1'], [['max_body_bytes' => 0], 'Should be greater than or equal to 1'], [['receiver' => ''], 'The receiver is a name of 1 to 64 letters'], [['receiver' => str_repeat('a', 65)], 'The receiver is a name of 1 to 64 letters'], [['receiver' => 'shop partner'], 'The receiver is a name of 1 to 64 letters'], [['receiver' => 12], 'The receiver is a name of 1 to 64 letters'], [['processed_retention' => 'PT9M'], 'A retention of PT9M, 540 seconds, is shorter than twice the timestamp tolerance, 600 seconds'], [['processed_retention' => 'PT4M', 'tolerance' => 121], 'shorter than twice the timestamp tolerance, 242 seconds'], [['processed_retention' => '7 days'], 'A retention is an ISO 8601 duration'], [['processed_retention' => 7], 'The processed_retention is an ISO 8601 duration, such as "P7D"']] as [$config, $message]) {
            try {
                $this->load([$config]);
                self::fail($message);
            } catch (InvalidConfigurationException $invalidConfigurationException) {
                self::assertStringContainsString($message, $invalidConfigurationException->getMessage());
            }
        }

        self::assertSame(['PT10M', 300], $this->load([['processed_retention' => 'PT10M']])->getDefinition(ProcessedRetention::class)->getArguments(), 'Twice the tolerance is the shortest retention.');
        self::assertSame(['a'], [] === $this->load([['audience' => 'a']])->getDefinition(WebhookReceiver::class)->getArguments() ? [] : [$this->load([['audience' => 'a']])->getDefinition(WebhookReceiver::class)->getArgument(2)]);
    }

    public function testTheWebhookTransportIsAcceptedWhileSymfonyWebhookIsInstalled(): void
    {
        self::assertTrue(interface_exists(TransportInterface::class));

        foreach ([true, false] as $enabled) {
            self::assertInstanceOf(ContainerBuilder::class, $this->load([['webhook_transport' => $enabled]]));
        }
    }

    public function testTheWebhookComponentIsLeftAloneByDefault(): void
    {
        $container = $this->load([]);

        self::assertFalse($container->hasDefinition(StandardWebhooksRequestSigner::class));
        self::assertFalse($container->hasDefinition(GuardedWebhookTransport::class));
        self::assertFalse($container->hasDefinition(RetryAfterSendWebhookHandler::class));
    }

    public function testTheWebhookTransportDecoratesTheComponentsServices(): void
    {
        $container = $this->load([['webhook_transport' => true, 'allow_plain_http' => true, 'allow_localhost' => true]]);

        $signer = $container->getDefinition(StandardWebhooksRequestSigner::class);
        self::assertSame(['webhook.signer', null, 0], $signer->getDecoratedService());
        self::assertEquals([new Reference(Signer::class), new Reference(SigningKeySource::class), new Reference('clock')], $signer->getArguments());

        $logger = new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE);
        $transport = $container->getDefinition(GuardedWebhookTransport::class);
        self::assertSame(['webhook.transport', null, 0], $transport->getDecoratedService());
        self::assertSame([['within' => 'webhook.transport.traceable']], $transport->getTag('container.decoration_order'));
        self::assertEquals([new Reference('.inner'), '$allowPlainHttp' => true, '$allowLocalhost' => true, '$allowedPorts' => [80, 443], '$clock' => new Reference('clock'), '$logger' => $logger], $transport->getArguments());

        $handler = $container->getDefinition(RetryAfterSendWebhookHandler::class);
        self::assertSame(['webhook.messenger.send_handler', null, 0], $handler->getDecoratedService());
        self::assertEquals([new Reference('.inner')], $handler->getArguments());

        $open = $this->load([['webhook_transport' => true, 'allow_private_networks' => true]]);
        self::assertEquals([new Reference('.inner'), '$allowPlainHttp' => false, '$allowLocalhost' => false, '$allowedPorts' => [80, 443], '$clock' => new Reference('clock'), '$logger' => $logger], $open->getDefinition(GuardedWebhookTransport::class)->getArguments());
    }

    /**
     * @param list<array<string, mixed>> $configs
     */
    private function load(array $configs): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $this->extension()->load($configs, $container);

        return $container;
    }

    /**
     * A container with the Webhook component, the bundle's `$configs` and the component's
     * `$webhook` loaded, then the bundle's prepending.
     *
     * @param list<array<string, mixed>> $configs
     * @param list<array<string, mixed>> $webhook
     */
    private function prependWith(array $configs, array $webhook): ContainerBuilder
    {
        $extension = $this->extension();
        self::assertInstanceOf(PrependExtensionInterface::class, $extension);
        $component = new WebhookBundle()->getContainerExtension();
        self::assertNotNull($component);

        $container = new ContainerBuilder();
        $container->registerExtension($component);
        $container->registerExtension($extension);
        foreach ($configs as $config) {
            $container->loadFromExtension('phil_standard_webhooks', $config);
        }

        foreach ($webhook as $config) {
            $container->loadFromExtension('webhook', $config);
        }

        $extension->prepend($container);

        return $container;
    }

    private function extension(): ExtensionInterface
    {
        $extension = new PhilStandardWebhooksBundle()->getContainerExtension();
        self::assertNotNull($extension);

        return $extension;
    }
}
