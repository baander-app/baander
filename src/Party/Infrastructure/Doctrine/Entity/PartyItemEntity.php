<?php

declare(strict_types=1);

namespace App\Party\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use Doctrine\ORM\Mapping as ORM;

// The party is a scalar column, not an association: an item changes state and place, so it
// cannot be read-only, and a loaded item must not lead a later flush to its removed party.
#[ORM\Entity]
#[ORM\Table(name: 'party_items')]
#[ORM\UniqueConstraint(name: 'uniq_party_items_public_id', columns: ['public_id'])]
#[ORM\Index(name: 'idx_party_items_session_id_position', columns: ['session_id', 'position'])]
#[ORM\Index(name: 'idx_party_items_video_id', columns: ['video_id'])]
#[ORM\Index(name: 'idx_party_items_song_id', columns: ['song_id'])]
#[ORM\Index(name: 'idx_party_items_added_by', columns: ['added_by'])]
class PartyItemEntity
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    #[ORM\GeneratedValue(strategy: 'NONE')]
    private Uuid $id;

    #[ORM\Column(type: 'public_id')]
    private PublicId $publicId;

    #[ORM\Column(type: 'uuid')]
    private Uuid $sessionId;

    #[ORM\Column(type: 'integer')]
    private int $position;

    #[ORM\Column(type: 'text')]
    private string $mediaKind;

    /** Set to NULL by fk_party_items_video_id when the video is deleted; never written back. */
    #[ORM\Column(type: 'uuid', nullable: true)]
    private ?Uuid $videoId;

    /** Set to NULL by fk_party_items_song_id when the song is deleted; never written back. */
    #[ORM\Column(type: 'uuid', nullable: true)]
    private ?Uuid $songId;

    #[ORM\Column(type: 'text')]
    private string $state;

    /** Set to NULL by fk_party_items_added_by when the adder's account is deleted; never written back. */
    #[ORM\Column(name: 'added_by', type: 'uuid', nullable: true)]
    private ?Uuid $addedBy;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $addedAt;

    #[ORM\Column(type: 'text')]
    private string $title;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $subtitle;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $artwork;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $addedByName;

    public function __construct(
        Uuid $id,
        Uuid $sessionId,
        int $position,
        string $mediaKind,
        ?Uuid $videoId,
        ?Uuid $songId,
        string $state,
        ?Uuid $addedBy,
        \DateTimeImmutable $addedAt,
        PublicId $publicId,
        string $title = '',
        ?string $subtitle = null,
        ?string $artwork = null,
        ?string $addedByName = null,
    ) {
        $this->id = $id;
        $this->publicId = $publicId;
        $this->sessionId = $sessionId;
        $this->position = $position;
        $this->mediaKind = $mediaKind;
        $this->videoId = $videoId;
        $this->songId = $songId;
        $this->state = $state;
        $this->addedBy = $addedBy;
        $this->addedAt = $addedAt;
        $this->title = $title;
        $this->subtitle = $subtitle;
        $this->artwork = $artwork;
        $this->addedByName = $addedByName;
    }

    public function getId(): Uuid { return $this->id; }
    public function getPublicId(): PublicId { return $this->publicId; }
    public function getSessionId(): Uuid { return $this->sessionId; }
    public function getPosition(): int { return $this->position; }
    public function getMediaKind(): string { return $this->mediaKind; }
    public function getVideoId(): ?Uuid { return $this->videoId; }
    public function getSongId(): ?Uuid { return $this->songId; }
    public function getState(): string { return $this->state; }
    public function getAddedBy(): ?Uuid { return $this->addedBy; }
    public function getAddedAt(): \DateTimeImmutable { return $this->addedAt; }
    public function getTitle(): string { return $this->title; }
    public function getSubtitle(): ?string { return $this->subtitle; }
    public function getArtwork(): ?string { return $this->artwork; }
    public function getAddedByName(): ?string { return $this->addedByName; }

    public function setPosition(int $position): void { $this->position = $position; }
    public function setState(string $state): void { $this->state = $state; }
}
