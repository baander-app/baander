<?php

declare(strict_types=1);

namespace App\Activity\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * A member's saved play queue. Written only by SavedPlayQueueStore's statements, so no instance is
 * ever managed; the mapping keeps the table in schema comparison. The song IDs carry no foreign key:
 * a deleted song stays in the list until the member saves another queue.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'saved_play_queues')]
class SavedPlayQueueEntity
{
    #[ORM\Id]
    #[ORM\Column(name: 'user_id', type: 'uuid')]
    private Uuid $userId;

    /** @var list<string> */
    #[ORM\Column(name: 'song_ids', type: 'json', options: ['jsonb' => true])]
    private array $songIds;

    #[ORM\Column(name: 'current_index', type: 'integer')]
    private int $currentIndex;

    #[ORM\Column(name: 'position_ms', type: 'bigint')]
    private int $positionMs;

    #[ORM\Column(type: 'text')]
    private string $client;

    #[ORM\Column(name: 'saved_at', type: 'datetime_immutable')]
    private DateTimeImmutable $savedAt;
}
