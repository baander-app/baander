<?php

declare(strict_types=1);

namespace App\Auth\Infrastructure\Repository;

use App\Auth\Application\DTO\GuestSetupTokenRecord;
use App\Auth\Application\Port\GuestSetupTokenRepositoryInterface;
use App\Auth\Infrastructure\Doctrine\Entity\GuestSetupTokenEntity;
use App\Auth\Infrastructure\Doctrine\Entity\UserEntity;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * Stores setup tokens in guest_setup_tokens. Reads return plain rows; a token is spent by one
 * guarded UPDATE, so of two concurrent redemptions one changes the row and the other none.
 */
#[AsAlias(GuestSetupTokenRepositoryInterface::class)]
final readonly class GuestSetupTokenRepository implements GuestSetupTokenRepositoryInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /** Runs where GuestSetupLinks issues, under the user row's lock, so no other issue interleaves the two statements. */
    public function issue(Uuid $userId, string $token, \DateTimeImmutable $expiresAt): void
    {
        $this->entityManager->createQuery('DELETE FROM ' . GuestSetupTokenEntity::class . ' t WHERE t.user = :user')
            ->setParameter('user', $userId->toString())
            ->execute();

        $row = new GuestSetupTokenEntity($this->entityManager->getReference(UserEntity::class, $userId), self::hash($token), $expiresAt);
        $this->entityManager->persist($row);
        $this->entityManager->flush();
        $this->entityManager->detach($row);
    }

    public function find(string $token): ?GuestSetupTokenRecord
    {
        /** @var list<array{userId: Uuid|string, expiresAt: \DateTimeImmutable, usedAt: \DateTimeImmutable|null}> $rows */
        $rows = $this->entityManager->createQuery(
            'SELECT IDENTITY(t.user) AS userId, t.expiresAt, t.usedAt FROM ' . GuestSetupTokenEntity::class . ' t WHERE t.tokenHash = :hash',
        )->setParameter('hash', self::hash($token))->getArrayResult();
        $row = array_first($rows);
        if ($row === null) {
            return null;
        }

        return new GuestSetupTokenRecord(
            $row['userId'] instanceof Uuid ? $row['userId'] : Uuid::fromString($row['userId']),
            $row['expiresAt'],
            $row['usedAt'],
        );
    }

    public function spend(Uuid $userId, string $token, \DateTimeImmutable $at): bool
    {
        return $this->entityManager->createQuery(
            'UPDATE ' . GuestSetupTokenEntity::class . ' t SET t.usedAt = :at'
            . ' WHERE t.user = :user AND t.tokenHash = :hash AND t.usedAt IS NULL AND t.expiresAt > :at',
        )
            ->setParameter('at', $at, Types::DATETIME_IMMUTABLE)
            ->setParameter('user', $userId->toString())
            ->setParameter('hash', self::hash($token))
            ->execute() === 1;
    }

    private static function hash(string $token): string
    {
        // Tokens are 256-bit random values, so a fast unsalted hash cannot be brute-forced.
        return hash('sha256', $token);
    }
}
