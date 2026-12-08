<?php

declare(strict_types=1);

namespace Phil\StandardWebhooksBundle\Tests\Functional;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Override;
use Phil\StandardWebhooksBundle\Infrastructure\Doctrine\ProcessedWebhookTable;
use Phil\StandardWebhooksBundle\Infrastructure\Http\WebhookSender;
use Phil\StandardWebhooksBundle\PhilStandardWebhooksBundle;
use Phil\StandardWebhooksBundle\Tests\Functional\App\RotatingKeyProvider;
use Phil\StandardWebhooksBundle\Tests\Functional\App\TestKernel;
use Phil\StandardWebhooksBundle\Tests\Functional\App\VaultSigningKeys;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * The signing keys read from the application's remote store, `signing_key_source`, instead of `signing_keys`: what
 * the sender signs with them, the receiver verifies, and the store is asked once per `signing_key_lifetime`.
 */
#[CoversClass(PhilStandardWebhooksBundle::class)]
final class RemoteSigningKeysTest extends FunctionalTestCase
{
    private const string BODY = '{"type":"invoice.paid","timestamp":"2026-10-31T12:00:00Z","data":{"id":"inv_1"},"audience":"receiver-1"}';

    protected function setUp(): void
    {
        parent::setUp();
        $entityManager = $this->service('doctrine.orm.entity_manager', EntityManagerInterface::class);
        foreach (new SchemaTool($entityManager)->getCreateSchemaSql([]) as $sql) {
            $this->service('doctrine.dbal.default_connection', Connection::class)->executeStatement($sql);
        }
    }

    public function testWhatIsSignedWithTheKeysOfTheStoreIsProcessed(): void
    {
        $sender = $this->service(WebhookSender::class, WebhookSender::class);
        $first = $sender->send('http://localhost/webhooks', self::BODY);
        $second = $sender->send('http://localhost/webhooks', self::BODY);

        // The ids are random: sorted like the query, not in the order of sending.
        $expected = [$first->value, $second->value];
        sort($expected);
        self::assertSame($expected, $this->service('doctrine.dbal.default_connection', Connection::class)->fetchFirstColumn(\sprintf('SELECT id FROM %s ORDER BY id', ProcessedWebhookTable::NAME)));
        self::assertSame(0, $this->service(RotatingKeyProvider::class, RotatingKeyProvider::class)->refreshes, 'Signed with the shared secret, the deliveries verify without a reload.');
        self::assertSame(1, $this->service(VaultSigningKeys::class, VaultSigningKeys::class)->calls, 'Within its lifetime, the keys of the store are kept in memory.');
    }

    /**
     * @param array<array-key, mixed> $options
     */
    #[Override]
    protected static function createKernel(array $options = []): KernelInterface
    {
        return new TestKernel('test', true, ['signing_keys' => [], 'signing_key_source' => VaultSigningKeys::class]);
    }
}
