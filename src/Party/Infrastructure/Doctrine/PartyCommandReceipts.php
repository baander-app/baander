<?php

declare(strict_types=1);

namespace App\Party\Infrastructure\Doctrine;

use App\Party\Application\Port\PartyCommandReceiptPortInterface;
use App\Party\Infrastructure\Doctrine\Entity\PartyCommandReceiptEntity;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;

/**
 * A receipt is written under the party's row lock, by one command at a time, and never changes;
 * it goes only with its party. A read without the lock answers a committed receipt or none.
 */
final readonly class PartyCommandReceipts implements PartyCommandReceiptPortInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function revisionOf(Uuid $sessionId, Uuid $requestId): ?int
    {
        return $this->entityManager
            ->find(PartyCommandReceiptEntity::class, ['sessionId' => $sessionId, 'requestId' => $requestId])
            ?->getRevision();
    }

    public function record(Uuid $sessionId, Uuid $requestId, int $revision, DateTimeImmutable $at): void
    {
        $this->entityManager->persist(new PartyCommandReceiptEntity($sessionId, $requestId, $revision, $at));
        $this->entityManager->flush();
    }
}
