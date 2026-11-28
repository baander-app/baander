<?php

declare(strict_types=1);

namespace App\Session\Infrastructure\Doctrine;

use App\Session\Application\Port\PlaybackViewingAuthorityInterface;
use App\Session\Infrastructure\Doctrine\Entity\ListeningSessionEntity;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use Doctrine\ORM\EntityManagerInterface;

final readonly class PlaybackViewingStore implements PlaybackViewingAuthorityInterface
{
    public function __construct(private EntityManagerInterface $entityManager) {}

    public function accepts(Uuid $memberId, string $generation, PublicId $videoId, string $titleKind, PublicId $titleId): bool
    {
        $row = $this->entityManager->createQuery(
            'SELECT s.media FROM ' . ListeningSessionEntity::class . ' s WHERE s.userId = :member AND s.viewingGeneration = :generation',
        )->setParameter('member', $memberId->toString())->setParameter('generation', $generation)->getOneOrNullResult();
        $media = $row['media'] ?? null;

        return is_array($media)
            && ($media['kind'] ?? null) === 'video'
            && ($media['publicId'] ?? null) === $videoId->toString()
            && ($media['viewing']['titleKind'] ?? null) === $titleKind
            && ($media['viewing']['titleId'] ?? null) === $titleId->toString();
    }
}
