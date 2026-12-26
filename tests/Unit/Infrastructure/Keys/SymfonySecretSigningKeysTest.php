<?php

declare(strict_types=1);

namespace Phil\StandardWebhooksBundle\Tests\Unit\Infrastructure\Keys;

use Override;
use Phil\StandardWebhooks\Exception\InvalidWebhookValue;
use Phil\StandardWebhooks\HmacSecret;
use Phil\StandardWebhooks\SigningKey;
use Phil\StandardWebhooksBundle\Application\SigningKeys;
use Phil\StandardWebhooksBundle\Infrastructure\Keys\SymfonySecretSigningKeys;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Secrets\DotenvVault;
use Symfony\Bundle\FrameworkBundle\Secrets\SodiumVault;

/**
 * On a real vault of Symfony's, in a directory of its own, as `secrets:set` writes it.
 */
#[CoversClass(SymfonySecretSigningKeys::class)]
final class SymfonySecretSigningKeysTest extends TestCase
{
    private string $directory;

    private SodiumVault $vault;

    #[Override]
    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/phil-standard-webhooks-bundle-vault-'.bin2hex(random_bytes(8));
        $this->vault = new SodiumVault($this->directory);
        self::assertTrue($this->vault->generateKeys());
    }

    #[Override]
    protected function tearDown(): void
    {
        $files = glob($this->directory.'/*');

        foreach (false === $files ? [] : $files as $file) {
            unlink($file);
        }

        rmdir($this->directory);
    }

    public function testTheKeysAreSeparatedBySpacesOrLineBreaksTheCurrentOneFirst(): void
    {
        $current = HmacSecret::generate();
        $previous = HmacSecret::generate();
        $older = HmacSecret::generate();
        $this->vault->seal('WEBHOOK_SIGNING_KEYS', \sprintf(" %s \n%s\t%s\n", $current->toString(), $previous->toString(), $older->toString()));

        self::assertSame([$current->toString(), [$previous->toString(), $older->toString()]], $this->encoded(new SymfonySecretSigningKeys($this->vault, 'WEBHOOK_SIGNING_KEYS')->signingKeys()));
    }

    public function testARotationIsSeenWithoutARestart(): void
    {
        $first = HmacSecret::generate();
        $rotated = HmacSecret::generate();
        $keys = new SymfonySecretSigningKeys($this->vault, 'WEBHOOK_SIGNING_KEYS');
        $this->vault->seal('WEBHOOK_SIGNING_KEYS', $first->toString());
        self::assertSame([$first->toString(), []], $this->encoded($keys->signingKeys()));

        $this->vault->seal('WEBHOOK_SIGNING_KEYS', $rotated->toString().' '.$first->toString());

        self::assertSame([$rotated->toString(), [$first->toString()]], $this->encoded($keys->signingKeys()));
    }

    public function testTheLocalVaultComesFirst(): void
    {
        $shared = HmacSecret::generate();
        $local = HmacSecret::generate();
        $this->vault->seal('WEBHOOK_SIGNING_KEYS', $shared->toString());
        $keys = new SymfonySecretSigningKeys($this->vault, 'WEBHOOK_SIGNING_KEYS', new DotenvVault($this->directory.'/.env.test.local'));

        self::assertSame([$shared->toString(), []], $this->encoded($keys->signingKeys()), 'A secret the local vault does not hold comes from the encrypted one.');

        $_ENV['WEBHOOK_SIGNING_KEYS'] = $local->toString();

        try {
            self::assertSame([$local->toString(), []], $this->encoded($keys->signingKeys()));
        } finally {
            unset($_ENV['WEBHOOK_SIGNING_KEYS']);
        }
    }

    public function testASecretTheVaultCannotRevealIsAnUnavailableStore(): void
    {
        try {
            new SymfonySecretSigningKeys($this->vault, 'WEBHOOK_SIGNING_KEYS')->signingKeys();
            self::fail('A missing secret gives no key.');
        } catch (RuntimeException $runtimeException) {
            self::assertStringStartsWith('The signing keys could not be read from the secret "WEBHOOK_SIGNING_KEYS": Secret "WEBHOOK_SIGNING_KEYS" not found in "', $runtimeException->getMessage(), "The vault's own reason is given.");
        }
    }

    public function testAVaultThatSaysNothingIsNamedSo(): void
    {
        $vault = new class($this->directory) extends SodiumVault {
            #[Override]
            public function reveal(string $name): ?string
            {
                return null;
            }

            #[Override]
            public function getLastMessage(): ?string
            {
                return null;
            }
        };

        $this->expectExceptionObject(new RuntimeException('The signing keys could not be read from the secret "WEBHOOK_SIGNING_KEYS": the vault revealed nothing.'));

        new SymfonySecretSigningKeys($vault, 'WEBHOOK_SIGNING_KEYS')->signingKeys();
    }

    public function testASecretWithoutAKeyIsAnUnavailableStore(): void
    {
        $this->vault->seal('WEBHOOK_SIGNING_KEYS', " \n\t");

        $this->expectExceptionObject(new RuntimeException('The secret "WEBHOOK_SIGNING_KEYS" holds no signing key.'));

        new SymfonySecretSigningKeys($this->vault, 'WEBHOOK_SIGNING_KEYS')->signingKeys();
    }

    public function testAMalformedKeyIsAMistakeNotAnUnavailableStore(): void
    {
        $this->vault->seal('WEBHOOK_SIGNING_KEYS', HmacSecret::generate()->toString().' not-a-key');

        $this->expectException(InvalidWebhookValue::class);

        new SymfonySecretSigningKeys($this->vault, 'WEBHOOK_SIGNING_KEYS')->signingKeys();
    }

    /**
     * @return array{string, list<string>}
     */
    private function encoded(SigningKeys $keys): array
    {
        [$current, $others] = $keys->split();

        return [$this->hmac($current), array_map($this->hmac(...), $others)];
    }

    private function hmac(SigningKey $key): string
    {
        self::assertInstanceOf(HmacSecret::class, $key);

        return $key->toString();
    }
}
