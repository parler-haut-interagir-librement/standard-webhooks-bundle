<?php

declare(strict_types=1);

namespace Phil\StandardWebhooksBundle\Tests\Functional;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Override;
use Phil\StandardWebhooksBundle\Infrastructure\Doctrine\ProcessedWebhookTable;
use Phil\StandardWebhooksBundle\Infrastructure\Http\DeliveryFailed;
use Phil\StandardWebhooksBundle\Infrastructure\Http\WebhookSender;
use Phil\StandardWebhooksBundle\PhilStandardWebhooksBundle;
use Phil\StandardWebhooksBundle\Tests\Functional\App\TestKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Secrets\SodiumVault;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * The signing keys held by a secret of Symfony's vault, `signing_key_secret`: what the sender signs with them, the
 * receiver verifies; when the secret can no longer be read, the last keys sign through the grace, then the delivery
 * fails, retryable.
 */
#[CoversClass(PhilStandardWebhooksBundle::class)]
final class SecretSigningKeysTest extends FunctionalTestCase
{
    private const string BODY = '{"type":"invoice.paid","timestamp":"2026-10-31T12:00:00Z","data":{"id":"inv_1"},"audience":"receiver-1"}';

    private const string SECRET = 'WEBHOOK_SIGNING_KEYS';

    protected function setUp(): void
    {
        $vault = $this->vault();
        $vault->generateKeys();
        $vault->seal(self::SECRET, TestKernel::HMAC_SECRET);
        parent::setUp();
        $entityManager = $this->service('doctrine.orm.entity_manager', EntityManagerInterface::class);
        foreach (new SchemaTool($entityManager)->getCreateSchemaSql([]) as $sql) {
            $this->service('doctrine.dbal.default_connection', Connection::class)->executeStatement($sql);
        }
    }

    public function testWhatIsSignedWithTheKeysOfTheSecretIsProcessed(): void
    {
        $id = $this->service(WebhookSender::class, WebhookSender::class)->send('http://localhost/webhooks', self::BODY);

        self::assertSame([$id->value], $this->service('doctrine.dbal.default_connection', Connection::class)->fetchFirstColumn(\sprintf('SELECT id FROM %s', ProcessedWebhookTable::NAME)));
    }

    public function testAnUnreadableSecretFailsRetryablyPastTheGrace(): void
    {
        $sender = $this->service(WebhookSender::class, WebhookSender::class);
        $clock = $this->service('clock', MockClock::class);
        $sender->send('http://localhost/webhooks', self::BODY);
        $this->vault()->remove(self::SECRET);

        $clock->sleep(60 + 119);
        $sender->send('http://localhost/webhooks', self::BODY);
        $clock->sleep(1);

        try {
            $sender->send('http://localhost/webhooks', self::BODY);
            self::fail('Past the grace, a delivery was signed without its keys.');
        } catch (DeliveryFailed $deliveryFailed) {
            self::assertTrue($deliveryFailed->retryable);
            self::assertSame(RuntimeException::class, $deliveryFailed->cause);
        }
    }

    /**
     * @param array<array-key, mixed> $options
     */
    #[Override]
    protected static function createKernel(array $options = []): KernelInterface
    {
        return new TestKernel('test', true, ['signing_keys' => [], 'signing_key_secret' => self::SECRET, 'signing_key_lifetime' => 60, 'signing_key_grace' => 120], [
            'framework' => ['secrets' => ['vault_directory' => self::directory(), 'decryption_env_var' => false]],
        ]);
    }

    private function vault(): SodiumVault
    {
        return new SodiumVault(self::directory());
    }

    private static function directory(): string
    {
        return sys_get_temp_dir().'/phil-standard-webhooks-bundle-test/vault';
    }
}
