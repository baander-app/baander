<?php

declare(strict_types=1);

namespace App\Party\Infrastructure\Doctrine\Repository;

use App\Party\Domain\Model\PartyItem;
use App\Party\Domain\Model\PartyItemState;
use App\Party\Domain\Repository\PartyItemRepositoryInterface;
use App\Party\Domain\ValueObject\ItemState;
use App\Party\Domain\ValueObject\MediaKind;
use App\Party\Domain\ValueObject\PartyItemSnapshot;
use App\Party\Infrastructure\Doctrine\Entity\PartyItemEntity;
use App\Shared\Domain\Model\Uuid;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;

final class PartyItemRepository implements PartyItemRepositoryInterface
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function save(PartyItem $item): void
    {
        $entity = $this->entityManager->find(PartyItemEntity::class, $item->getId()) ?? $this->newEntity($item);
        $entity->setPosition($item->getPosition());
        $entity->setState($item->getItemState()->value);
        $this->entityManager->persist($entity);
        $this->entityManager->flush();
    }

    public function remove(PartyItem $item): void
    {
        $entity = $this->entityManager->find(PartyItemEntity::class, $item->getId());
        if ($entity === null) {
            return;
        }

        $this->entityManager->remove($entity);
        $this->entityManager->flush();
    }

    public function findBySession(Uuid $sessionId): array
    {
        // The refresh hint overwrites an item entity loaded earlier through the same unit of
        // work with the stored row, so a turn under the party's lock sees what the last one wrote.
        /** @var list<PartyItemEntity> $entities */
        $entities = $this->entityManager
            ->createQuery(
                'SELECT item FROM ' . PartyItemEntity::class . ' item'
                . ' WHERE item.sessionId = :session'
                . ' ORDER BY item.position ASC, item.id ASC',
            )
            ->setParameter('session', $sessionId, 'uuid')
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();

        return array_map($this->toDomain(...), $entities);
    }

    public function clearAdder(Uuid $userId): void
    {
        // SQL for a bulk update; the identity map's items keep their adder, which no save writes.
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE party_items SET added_by = NULL WHERE added_by = :user',
            ['user' => $userId->toString()],
        );
    }

    /** The media reference and the snapshot are written once, here; only the media's foreign key clears its reference afterwards. */
    private function newEntity(PartyItem $item): PartyItemEntity
    {
        $media = $item->getMediaId();
        $snapshot = $item->getSnapshot();

        return new PartyItemEntity(
            $item->getId(),
            $item->getSessionId(),
            $item->getPosition(),
            $item->getMediaKind()->value,
            $item->getMediaKind() === MediaKind::Video ? $media : null,
            $item->getMediaKind() === MediaKind::Song ? $media : null,
            $item->getItemState()->value,
            $item->getAddedBy(),
            $item->getAddedAt(),
            $item->getPublicId(),
            $snapshot->title,
            $snapshot->subtitle,
            $snapshot->artwork,
            $snapshot->addedByName,
        );
    }

    private function toDomain(PartyItemEntity $entity): PartyItem
    {
        $mediaKind = MediaKind::from($entity->getMediaKind());

        return PartyItem::reconstitute(new PartyItemState(
            id: $entity->getId(),
            sessionId: $entity->getSessionId(),
            position: $entity->getPosition(),
            mediaKind: $mediaKind,
            mediaId: match ($mediaKind) {
                MediaKind::Video => $entity->getVideoId(),
                MediaKind::Song => $entity->getSongId(),
            },
            state: ItemState::from($entity->getState()),
            addedBy: $entity->getAddedBy(),
            addedAt: $entity->getAddedAt(),
            publicId: $entity->getPublicId(),
            snapshot: new PartyItemSnapshot(
                $entity->getTitle(),
                $entity->getSubtitle(),
                $entity->getArtwork(),
                $entity->getAddedByName(),
            ),
        ));
    }
}
