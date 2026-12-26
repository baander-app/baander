<?php

declare(strict_types=1);

namespace App\Activity\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * A member's rating of a song, from 1 to 5. Written only by DBAL statements (RatingStore and the
 * merge adapters), so no instance is ever managed; the mapping keeps the table in schema comparison.
 * Its song's or its member's deletion removes it.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'song_ratings')]
#[ORM\Index(name: 'idx_song_ratings_user_id_song_id', columns: ['user_id', 'song_id'])]
class SongRatingEntity
{
    #[ORM\Id]
    #[ORM\Column(name: 'song_id', type: 'uuid')]
    private Uuid $songId;

    #[ORM\Id]
    #[ORM\Column(name: 'user_id', type: 'uuid')]
    private Uuid $userId;

    #[ORM\Column(name: 'rating', type: 'smallint')]
    private int $rating;

    #[ORM\Column(name: 'rated_at', type: 'datetime_immutable')]
    private DateTimeImmutable $ratedAt;
}
