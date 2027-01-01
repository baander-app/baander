<?php

declare(strict_types=1);

namespace App\Notification\Infrastructure\Push;

use App\Notification\Application\DTO\PushServerKeys;
use App\Notification\Application\Port\PushServerKeysInterface;
use App\Notification\Application\Port\WebhookSecretPortInterface;
use Defuse\Crypto\Exception\CryptoException;
use Doctrine\DBAL\Connection;
use Minishlink\WebPush\VAPID;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsAlias(PushServerKeysInterface::class)]
final class StoredPushServerKeys implements PushServerKeysInterface
{
    /** The pair opened last. Opening costs a key derivation, so it happens once for each pair and process. */
    private ?PushServerKeys $opened = null;

    public function __construct(
        private readonly Connection $connection,
        private readonly WebhookSecretPortInterface $cipher,
        #[Autowire(env: 'VAPID_PUBLIC_KEY')]
        private readonly string $publicKey,
        #[Autowire(env: 'VAPID_PRIVATE_KEY')]
        #[\SensitiveParameter]
        private readonly string $privateKey,
    ) {}

    public function current(): PushServerKeys
    {
        if ($this->publicKey !== '' && $this->privateKey !== '') {
            return new PushServerKeys($this->publicKey, $this->privateKey);
        }

        $stored = $this->stored() ?? $this->made();

        return $this->opened($stored) ?? $this->opened($this->replaced($stored['public_key'])) ?? throw new \RuntimeException('The key pair for push messages cannot be opened.');
    }

    /** @return array{public_key: string, sealed_private_key: string}|null */
    private function stored(): ?array
    {
        /** @var array{public_key: string, sealed_private_key: string}|false $row */
        $row = $this->connection->fetchAssociative('SELECT public_key, sealed_private_key FROM push_server_keys');

        return $row === false ? null : $row;
    }

    /** @return array{public_key: string, sealed_private_key: string} */
    private function made(): array
    {
        $this->connection->executeStatement(
            'INSERT INTO push_server_keys (id, public_key, sealed_private_key, created_at) VALUES (1, :public, :private, now()) ON CONFLICT (id) DO NOTHING',
            $this->newPair(),
        );

        return $this->stored() ?? throw new \LogicException('The key pair for push messages was not stored.');
    }

    /**
     * For a private key sealed under an earlier APP_SECRET. Of processes that replace it at once the first wins. A pair
     * made in the last hour stays, so that a process that still has the earlier secret does not replace it in turn.
     *
     * @return array{public_key: string, sealed_private_key: string}
     */
    private function replaced(string $unreadable): array
    {
        $this->connection->executeStatement(
            'UPDATE push_server_keys SET public_key = :public, sealed_private_key = :private, created_at = now() WHERE public_key = :unreadable AND created_at < now() - INTERVAL \'1 hour\'',
            [...$this->newPair(), 'unreadable' => $unreadable],
        );

        return $this->stored() ?? $this->made();
    }

    /** @return array{public: string, private: string} */
    private function newPair(): array
    {
        $pair = VAPID::createVapidKeys();

        return ['public' => $pair['publicKey'], 'private' => $this->cipher->encrypt($pair['privateKey'])];
    }

    /** @param array{public_key: string, sealed_private_key: string} $stored */
    private function opened(array $stored): ?PushServerKeys
    {
        if ($this->opened?->publicKey !== $stored['public_key']) {
            try {
                $this->opened = new PushServerKeys($stored['public_key'], $this->cipher->decrypt($stored['sealed_private_key']));
            } catch (CryptoException) {
                return null;
            }
        }

        return $this->opened;
    }
}
