<?php

declare(strict_types=1);

namespace App\Session\Infrastructure\Doctrine;

use App\Session\Application\Port\ReceiverPlaybackGrantStoreInterface;
use App\Session\Infrastructure\Doctrine\Entity\ListeningSessionEntity;
use App\Session\Infrastructure\Doctrine\Entity\PlaybackDestinationEntity;
use App\Session\Infrastructure\Doctrine\Entity\ReceiverPlaybackGrantEntity;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Doctrine\Type\InstantType;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Grants change through guarded DQL statements and are read as plain rows. The opaque token is
 * presented by receivers on every media request, so only its hash is stored and compared.
 */
final readonly class ReceiverPlaybackGrantStore implements ReceiverPlaybackGrantStoreInterface
{
    public function __construct(private EntityManagerInterface $entityManager) {}

    public function destination(string $owner, string $publicId): ?array
    {
        $found = $this->rows(
            'SELECT d.id, d.publicId FROM ' . PlaybackDestinationEntity::class . ' d WHERE d.userId = :owner AND d.publicId = :publicId',
            ['owner' => $owner, 'publicId' => $publicId],
            limit: 1,
        )[0] ?? null;

        return $found === null ? null : ['id' => $found['id']->toString(), 'public_id' => $found['publicId']];
    }

    public function insert(array $grant): void
    {
        $this->insertRow(new ReceiverPlaybackGrantEntity(
            Uuid::fromString($grant['id']),
            Uuid::fromString($grant['user_id']),
            Uuid::fromString($grant['session_id']),
            Uuid::fromString($grant['destination_id']),
            $grant['media_kind'],
            $grant['media_public_id'],
            $grant['delivery'],
            $grant['token_hash'],
            $grant['renewal_token_hash'] ?? null,
            new \DateTimeImmutable($grant['created_at']),
            new \DateTimeImmutable($grant['expires_at']),
        ));
    }

    public function activeByTokenHash(string $tokenHash): ?array
    {
        $row = $this->rows(
            'SELECT g FROM ' . ReceiverPlaybackGrantEntity::class . ' g'
            . ' WHERE g.tokenHash = :hash AND g.revokedAt IS NULL AND g.expiresAt > CURRENT_TIMESTAMP()',
            ['hash' => $tokenHash],
            limit: 1,
        )[0] ?? null;

        return $row === null ? null : self::columns($row);
    }

    public function find(string $owner, string $grantId): ?array
    {
        $row = $this->rows(
            'SELECT g FROM ' . ReceiverPlaybackGrantEntity::class . ' g WHERE g.id = :id AND g.userId = :owner',
            ['id' => Uuid::fromString($grantId)->toString(), 'owner' => $owner],
            limit: 1,
        )[0] ?? null;

        return $row === null ? null : self::columns($row);
    }

    public function sessionPlayback(string $owner, string $sessionId): ?array
    {
        $row = $this->rows(
            'SELECT s.id, s.media, s.desiredState FROM ' . ListeningSessionEntity::class . ' s WHERE s.id = :id AND s.userId = :owner',
            ['id' => Uuid::fromString($sessionId)->toString(), 'owner' => $owner],
            limit: 1,
        )[0] ?? null;

        return $row === null ? null : ['media' => $row['media'], 'desired_state' => $row['desiredState']];
    }

    public function ownerOfRenewal(string $grantId, string $renewalTokenHash): ?string
    {
        $owner = $this->entityManager->createQuery(
            'SELECT g.userId FROM ' . ReceiverPlaybackGrantEntity::class . ' g'
            . ' WHERE g.id = :id AND g.renewalTokenHash = :hash AND g.revokedAt IS NULL AND g.expiresAt > CURRENT_TIMESTAMP()',
        )->setParameters(['id' => Uuid::fromString($grantId)->toString(), 'hash' => $renewalTokenHash])->getOneOrNullResult()['userId'] ?? null;

        return $owner === null ? null : (string) $owner;
    }

    public function findActiveWithRenewalHash(string $grantId, string $renewalTokenHash): ?array
    {
        $row = $this->rows(
            'SELECT g FROM ' . ReceiverPlaybackGrantEntity::class . ' g'
            . ' WHERE g.id = :id AND g.renewalTokenHash = :hash AND g.revokedAt IS NULL AND g.expiresAt > CURRENT_TIMESTAMP()',
            ['id' => Uuid::fromString($grantId)->toString(), 'hash' => $renewalTokenHash],
            limit: 1,
        )[0] ?? null;

        return $row === null ? null : self::columns($row);
    }

    public function renew(string $owner, string $grantId, \DateTimeImmutable $expiresAt): ?array
    {
        $id = Uuid::fromString($grantId)->toString();
        $changed = $this->change(
            'UPDATE ' . ReceiverPlaybackGrantEntity::class . ' g SET g.renewedAt = CURRENT_TIMESTAMP(), g.expiresAt = :expires'
            . ' WHERE g.id = :id AND g.userId = :owner AND g.revokedAt IS NULL AND g.expiresAt > CURRENT_TIMESTAMP()',
            ['id' => $id, 'owner' => $owner, 'expires' => $expiresAt],
            ['expires' => Types::DATETIME_IMMUTABLE],
        );

        return $changed === 0 ? null : $this->find($owner, $id);
    }

    public function revoke(string $owner, string $grantId): void
    {
        $this->change(
            'UPDATE ' . ReceiverPlaybackGrantEntity::class . ' g SET g.revokedAt = COALESCE(g.revokedAt, CURRENT_TIMESTAMP())'
            . ' WHERE g.id = :id AND g.userId = :owner',
            ['id' => Uuid::fromString($grantId)->toString(), 'owner' => $owner],
        );
    }

    public function revokeForSession(string $owner, string $sessionId): void
    {
        $this->change(
            'UPDATE ' . ReceiverPlaybackGrantEntity::class . ' g SET g.revokedAt = CURRENT_TIMESTAMP()'
            . ' WHERE g.sessionId = :session AND g.userId = :owner AND g.revokedAt IS NULL',
            ['session' => Uuid::fromString($sessionId)->toString(), 'owner' => $owner],
        );
    }

    public function revokeForDestination(string $owner, string $destinationId): void
    {
        $this->change(
            'UPDATE ' . ReceiverPlaybackGrantEntity::class . ' g SET g.revokedAt = CURRENT_TIMESTAMP()'
            . ' WHERE g.destinationId = :destination AND g.userId = :owner AND g.revokedAt IS NULL',
            ['destination' => Uuid::fromString($destinationId)->toString(), 'owner' => $owner],
        );
    }

    /** @param array<string,mixed> $parameters
     * @return list<array<string,mixed>>
     */
    private function rows(string $dql, array $parameters, ?int $limit = null): array
    {
        $query = $this->entityManager->createQuery($dql)->setParameters($parameters)->setMaxResults($limit ?? 100);
        if ($this->entityManager->getConnection()->isTransactionActive()) {
            $query->setLockMode(LockMode::PESSIMISTIC_WRITE);
        }

        return $query->getArrayResult();
    }

    /** @param array<string,mixed> $parameters
     * @param array<string,string> $types
     */
    private function change(string $dql, array $parameters, array $types = []): int
    {
        $query = $this->entityManager->createQuery($dql);
        foreach ($parameters as $name => $value) {
            $query->setParameter($name, $value, $types[$name] ?? null);
        }

        return (int) $query->execute();
    }

    private function insertRow(object $row): void
    {
        $this->entityManager->persist($row);
        $this->entityManager->flush();
        $this->entityManager->detach($row);
    }

    /**
     * @param array<string,mixed> $fields
     * @return array<string,mixed>
     */
    private static function columns(array $fields): array
    {
        $row = [];
        foreach ($fields as $field => $value) {
            $name = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $field));
            $row[$name] = match (true) {
                $value instanceof Uuid => $value->toString(),
                $value instanceof \DateTimeImmutable => $value->format(InstantType::WRITE_FORMAT),
                default => $value,
            };
        }
        if (!isset($row['id'])) {
            throw new ConflictException('Receiver playback grant is unavailable.');
        }

        return $row;
    }
}
