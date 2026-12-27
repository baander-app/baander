<?php

declare(strict_types=1);

namespace App\Session\Infrastructure\Doctrine;

use App\Session\Application\Port\CompanionAssociationStoreInterface;
use App\Session\Infrastructure\Doctrine\Entity\CompanionAssociationEntity;
use App\Session\Infrastructure\Doctrine\Entity\CompanionPairingCodeEntity;
use App\Shared\Domain\Model\Uuid;
use Doctrine\ORM\EntityManagerInterface;

/**
 * A pairing and a removal take the owner's account row FOR KEY SHARE before any other row, the mode
 * the foreign-key checks of a pairing need later. An account deletion then waits before its cascade
 * holds the codes, devices, associations and grants that they write. DQL has no FOR KEY SHARE.
 */
final readonly class CompanionAssociationStore implements CompanionAssociationStoreInterface
{
    public function __construct(private EntityManagerInterface $entityManager) {}

    public function createPairingCode(string $userId, string $codeHash, \DateTimeImmutable $createdAt, \DateTimeImmutable $expiresAt): void
    {
        $this->insert(new CompanionPairingCodeEntity(new Uuid(), Uuid::fromString($userId), $codeHash, $createdAt, $expiresAt));
    }

    public function consumePairingCode(string $codeHash): ?string
    {
        $connection = $this->entityManager->getConnection();
        $connection->executeQuery(<<<'SQL'
            SELECT 1 FROM users account
            WHERE account.id = (SELECT code.user_id FROM companion_pairing_codes code WHERE code.code_hash = :hash)
            FOR KEY SHARE OF account
            SQL, ['hash' => $codeHash])->free();
        // The code was read without a lock, so whether it still counts is decided here. A single guarded
        // UPDATE consumes it atomically; DQL has no RETURNING clause.
        $owner = $connection->fetchOne(<<<'SQL'
            UPDATE companion_pairing_codes code
            SET consumed_at = CURRENT_TIMESTAMP
            FROM users account
            WHERE code.code_hash = :hash AND code.consumed_at IS NULL AND code.expires_at > CURRENT_TIMESTAMP
              AND account.id = code.user_id AND NOT account.disabled
              AND (NOT account.guest OR account.guest_expires_at IS NULL OR account.guest_expires_at > CURRENT_TIMESTAMP)
            RETURNING code.user_id
            SQL, ['hash' => $codeHash]);

        return is_string($owner) ? $owner : null;
    }

    public function createAssociation(array $association): void
    {
        $this->insert(new CompanionAssociationEntity(
            Uuid::fromString($association['id']),
            Uuid::fromString($association['user_id']),
            Uuid::fromString($association['device_id']),
            $association['name'],
            $association['credential_hash'],
            $association['created_at'],
        ));
    }

    public function associationByCredential(string $companionId, string $credentialHash): ?array
    {
        $row = $this->entityManager->getConnection()->fetchAssociative(<<<'SQL'
            SELECT association.id, association.user_id, association.device_id, association.name,
                   association.created_at, association.last_seen_at, association.revoked_at
              FROM companion_associations association
              JOIN users account ON account.id = association.user_id
             WHERE association.id = :id AND association.credential_hash = :hash AND association.revoked_at IS NULL
               AND NOT account.disabled
               AND (NOT account.guest OR account.guest_expires_at IS NULL OR account.guest_expires_at > clock_timestamp())
            SQL, ['id' => $companionId, 'hash' => $credentialHash]);

        return $row === false ? null : self::format($row);
    }

    public function channelContext(string $companionId): ?array
    {
        $row = $this->entityManager->getConnection()->fetchAssociative(<<<'SQL'
            SELECT association.id, association.user_id, association.device_id, association.name,
                   association.created_at, association.last_seen_at, association.revoked_at
              FROM companion_associations association
              JOIN users account ON account.id = association.user_id
             WHERE association.id = :id AND association.revoked_at IS NULL
               AND NOT account.disabled
               AND (NOT account.guest OR account.guest_expires_at IS NULL OR account.guest_expires_at > clock_timestamp())
            SQL, ['id' => $companionId]);

        return $row === false ? null : self::format($row);
    }

    public function listForOwner(string $userId): array
    {
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(<<<'SQL'
            SELECT id, user_id, device_id, name, created_at, last_seen_at, revoked_at
              FROM companion_associations
             WHERE user_id = :owner AND revoked_at IS NULL
             ORDER BY created_at, id
            SQL, ['owner' => $userId]);

        return array_map(self::format(...), $rows);
    }

    public function markSeen(string $companionId): void
    {
        $this->entityManager->createQuery(
            'UPDATE ' . CompanionAssociationEntity::class . ' a SET a.lastSeenAt = CURRENT_TIMESTAMP() WHERE a.id = :id AND a.revokedAt IS NULL',
        )->setParameter('id', Uuid::fromString($companionId)->toString())->execute();
    }

    public function revoke(string $userId, string $companionId): void
    {
        $this->entityManager->getConnection()
            ->executeQuery('SELECT 1 FROM users WHERE id = :owner FOR KEY SHARE', ['owner' => Uuid::fromString($userId)->toString()])->free();
        $this->entityManager->createQuery(
            'UPDATE ' . CompanionAssociationEntity::class . ' a SET a.revokedAt = COALESCE(a.revokedAt, CURRENT_TIMESTAMP()) WHERE a.id = :id AND a.userId = :owner',
        )->setParameters(['id' => Uuid::fromString($companionId)->toString(), 'owner' => Uuid::fromString($userId)->toString()])->execute();
    }

    public function ownsDestination(string $userId, string $destinationPublicId, string $deviceId): bool
    {
        return $this->entityManager->getConnection()->fetchOne(
            'SELECT 1 FROM playback_destinations WHERE user_id = :owner AND public_id = :public AND device_id = :device',
            ['owner' => $userId, 'public' => $destinationPublicId, 'device' => Uuid::fromString($deviceId)->toString()],
        ) !== false;
    }

    public function destinationIdsForDevice(string $userId, string $deviceId): array
    {
        $ids = $this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT id FROM playback_destinations WHERE user_id = :owner AND device_id = :device',
            ['owner' => $userId, 'device' => Uuid::fromString($deviceId)->toString()],
        );

        return array_map(static fn(mixed $id): string => is_string($id) ? $id : '', $ids);
    }

    private function insert(object $row): void
    {
        $this->entityManager->persist($row);
        $this->entityManager->flush();
        $this->entityManager->detach($row);
    }

    /** @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function format(array $row): array
    {
        foreach (['created_at', 'last_seen_at', 'revoked_at'] as $field) {
            if (is_string($row[$field] ?? null)) {
                $row[$field] = (new \DateTimeImmutable($row[$field]))->format(\DateTimeInterface::ATOM);
            }
        }
        foreach (['id', 'user_id', 'device_id'] as $field) {
            if ($row[$field] instanceof Uuid) {
                $row[$field] = $row[$field]->toString();
            }
        }

        return $row;
    }
}
