<?php

declare(strict_types=1);

namespace Phil\StandardWebhooksBundle\Tests\Unit\Infrastructure\Keys;

use DateTimeImmutable;
use Phil\SecretsRotation\Exception\UnknownSecret;
use Phil\SecretsRotation\Generator\RandomText;
use Phil\SecretsRotation\Inventory;
use Phil\SecretsRotation\RetirementPolicy;
use Phil\SecretsRotation\Rotator;
use Phil\SecretsRotation\SecretDefinition;
use Phil\SecretsRotation\Store\InMemoryKeyRingStore;
use Phil\SecretsRotationBundle\Application\KeyRings;
use Phil\StandardWebhooks\HmacSecret;
use Phil\StandardWebhooks\Signer;
use Phil\StandardWebhooks\SigningKey;
use Phil\StandardWebhooks\Verifier;
use Phil\StandardWebhooks\WebhookId;
use Phil\StandardWebhooks\WebhookTimestamp;
use Phil\StandardWebhooksBundle\Infrastructure\Keys\KeyRingSigningKeys;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Clock\MockClock;

/**
 * On a ring in memory, rotated by the library's own Rotator: what the keys sign, a receiver that knows a material as a
 * `whsec_` secret verifies.
 */
#[CoversClass(KeyRingSigningKeys::class)]
final class KeyRingSigningKeysTest extends TestCase
{
    public function testEachMaterialSignsTheCurrentOneFirst(): void
    {
        $rotator = new Rotator(new Inventory(new SecretDefinition('webhooks', RetirementPolicy::immediately())), new InMemoryKeyRingStore(), new MockClock('2026-12-01'));
        $previous = $rotator->initialize('webhooks')->current()->material();
        $rotator->create('webhooks');
        $current = $rotator->stage('webhooks')->staged()?->material();
        $rotator->promote('webhooks');
        self::assertIsString($current);

        $keys = new KeyRingSigningKeys(new KeyRings($rotator), 'webhooks')->signingKeys();

        self::assertSame(2, $keys->__debugInfo()['keys']);
        [$first, $others] = $keys->split();
        self::assertEquals($this->secret($current), $first);
        self::assertEquals([$this->secret($previous)], $others);
        $this->assertVerifiedBy($this->secret($previous), $first, $others);
    }

    public function testATextMaterialIsUsedAsItsBytes(): void
    {
        $rotator = new Rotator(new Inventory(new SecretDefinition('webhooks', RetirementPolicy::immediately(), generator: new RandomText())), new InMemoryKeyRingStore(), new MockClock('2026-12-01'));
        $material = $rotator->initialize('webhooks')->current()->material();

        [$first] = new KeyRingSigningKeys(new KeyRings($rotator), 'webhooks')->signingKeys()->split();

        self::assertEquals($this->secret($material), $first);
    }

    public function testARingNotYetInitializedIsAnUnavailableStore(): void
    {
        $rotator = new Rotator(new Inventory(new SecretDefinition('webhooks', RetirementPolicy::immediately())), new InMemoryKeyRingStore(), new MockClock('2026-12-01'));

        try {
            new KeyRingSigningKeys(new KeyRings($rotator), 'webhooks')->signingKeys();
            self::fail('A ring not initialized gave keys.');
        } catch (RuntimeException $runtimeException) {
            self::assertInstanceOf(UnknownSecret::class, $runtimeException);
        }
    }

    private function secret(string $material): HmacSecret
    {
        return HmacSecret::fromString(HmacSecret::PREFIX.sodium_bin2base64($material, \SODIUM_BASE64_VARIANT_ORIGINAL));
    }

    /**
     * @param list<SigningKey> $others
     */
    private function assertVerifiedBy(HmacSecret $receiverKey, SigningKey $first, array $others): void
    {
        $id = WebhookId::fromString('msg_1');
        $timestamp = WebhookTimestamp::fromDateTime(new DateTimeImmutable('2026-12-01'));
        $headers = new Signer()->sign($id, $timestamp, '{}', $first, ...$others);

        self::assertTrue(new Verifier()->signatureVerifies($headers, '{}', [$receiverKey]));
    }
}
