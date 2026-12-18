<?php

declare(strict_types=1);

namespace Phil\StandardWebhooksBundle\Tests\Functional;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Override;
use Phil\SecretsRotation\Key;
use Phil\SecretsRotation\KeyRing;
use Phil\SecretsRotation\Rotator;
use Phil\SecretsRotation\Store\InMemoryKeyRingStore;
use Phil\StandardWebhooks\HmacSecret;
use Phil\StandardWebhooksBundle\Infrastructure\Doctrine\ProcessedWebhookTable;
use Phil\StandardWebhooksBundle\Infrastructure\Http\DeliveryFailed;
use Phil\StandardWebhooksBundle\Infrastructure\Http\WebhookSender;
use Phil\StandardWebhooksBundle\PhilStandardWebhooksBundle;
use Phil\StandardWebhooksBundle\Tests\Functional\App\TestKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * The signing keys of a key ring of phil/secrets-rotation-bundle, `signing_key_ring`: the ring holds the HMAC secret
 * the receiver knows; once rotated, the new key signs beside it; once that secret is compromised, the receiver refuses.
 */
#[CoversClass(PhilStandardWebhooksBundle::class)]
final class KeyRingSigningKeysTest extends FunctionalTestCase
{
    private const string BODY = '{"type":"invoice.paid","timestamp":"2026-10-31T12:00:00Z","data":{"id":"inv_1"},"audience":"receiver-1"}';

    protected function setUp(): void
    {
        parent::setUp();
        $entityManager = $this->service('doctrine.orm.entity_manager', EntityManagerInterface::class);
        foreach (new SchemaTool($entityManager)->getCreateSchemaSql([]) as $sql) {
            $this->service('doctrine.dbal.default_connection', Connection::class)->executeStatement($sql);
        }
        // The ring's first key is the HMAC secret the receiver knows, by its bytes.
        $material = sodium_base642bin(substr(TestKernel::HMAC_SECRET, \strlen(HmacSecret::PREFIX)), \SODIUM_BASE64_VARIANT_ORIGINAL);
        $this->service('app.rings', InMemoryKeyRingStore::class)->save(KeyRing::initial('webhooks', Key::current(1, $material, new DateTimeImmutable(TestKernel::NOW))));
    }

    public function testWhatIsSignedWithTheKeysOfTheRingIsProcessedThroughARotation(): void
    {
        $sender = $this->service(WebhookSender::class, WebhookSender::class);
        $rotator = $this->service(Rotator::class, Rotator::class);

        $first = $sender->send('http://localhost/webhooks', self::BODY);
        $rotator->create('webhooks');
        $rotator->stage('webhooks');
        $rotator->promote('webhooks');
        $this->service('clock', MockClock::class)->sleep(61);
        $second = $sender->send('http://localhost/webhooks', self::BODY);

        self::assertEqualsCanonicalizing([$first->value, $second->value], $this->service('doctrine.dbal.default_connection', Connection::class)->fetchFirstColumn(\sprintf('SELECT id FROM %s', ProcessedWebhookTable::NAME)));
    }

    public function testOnceTheSecretIsCompromisedTheReceiverNoLongerAccepts(): void
    {
        $sender = $this->service(WebhookSender::class, WebhookSender::class);
        $this->service(Rotator::class, Rotator::class)->compromise('webhooks');
        $this->service('clock', MockClock::class)->sleep(61);

        try {
            $sender->send('http://localhost/webhooks', self::BODY);
            self::fail('A delivery signed after the compromise was accepted.');
        } catch (DeliveryFailed $deliveryFailed) {
            self::assertSame(401, $deliveryFailed->status);
        }
    }

    /**
     * @param array<array-key, mixed> $options
     */
    #[Override]
    protected static function createKernel(array $options = []): KernelInterface
    {
        return new TestKernel('test', true, ['signing_keys' => [], 'signing_key_ring' => 'webhooks', 'signing_key_lifetime' => 60], [
            'phil_secrets_rotation' => ['store' => 'app.rings', 'secrets' => ['webhooks' => ['retirement' => 'immediately']]],
        ]);
    }
}
