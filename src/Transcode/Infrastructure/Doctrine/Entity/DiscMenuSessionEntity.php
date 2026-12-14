<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\Uuid;
use Doctrine\ORM\Mapping as ORM;

/**
 * Rows change only through guarded statements, never through a managed-entity flush: the disc
 * menu session store's, and the transcode session share's, which closes a session that gives way
 * to a start. The owner and video foreign keys are declared by TranscodeForeignKeys.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'disc_menu_sessions')]
#[ORM\Index(name: 'idx_disc_menu_sessions_owner_user_id_status', columns: ['owner_user_id', 'status'])]
#[ORM\Index(name: 'idx_disc_menu_sessions_video_id', columns: ['video_id'])]
// The partial predicates are written as PostgreSQL reports them.
#[ORM\Index(name: 'idx_disc_menu_sessions_created_at_id', columns: ['created_at', 'id'], options: ['where' => "(status = 'preparing'::text)"])]
#[ORM\Index(
    name: 'idx_disc_menu_sessions_created_at_id_final',
    columns: ['created_at', 'id'],
    options: ['where' => "(status = ANY (ARRAY['failed'::text, 'closed'::text]))"],
)]
// One live session per player: the owner and the playback client that opened it.
#[ORM\UniqueConstraint(
    name: 'uniq_disc_menu_sessions_owner_user_id_client_id',
    columns: ['owner_user_id', 'client_id'],
    options: ['where' => "(status = ANY (ARRAY['preparing'::text, 'menu'::text, 'content'::text]))"],
)]
final class DiscMenuSessionEntity
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    #[ORM\GeneratedValue(strategy: 'NONE')]
    private Uuid $id;

    #[ORM\Column(type: 'uuid')]
    private Uuid $ownerUserId;

    /** The playback client identity of the player that opened the session. */
    #[ORM\Column(type: 'uuid')]
    private Uuid $clientId;

    #[ORM\Column(type: 'uuid')]
    private Uuid $videoId;

    /** Copy of the video's immutable public ID, so a session poll reads one row of one table. */
    #[ORM\Column(type: 'text')]
    private string $videoPublicId;

    #[ORM\Column(type: 'text')]
    private string $status;

    #[ORM\Column(type: 'integer')]
    private int $revision;

    /** @var array<string, mixed> */
    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    private array $state;

    /** @var list<array{sequence: int, command: string}> */
    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    private array $inputs;

    #[ORM\Column(type: 'integer')]
    private int $lastInputSequence;

    #[ORM\Column(type: 'integer')]
    private int $forwardedInputSequence;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $claimToken;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $leaseExpiresAt;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $clientReadAt;

    /**
     * Since when the session has waited for its member: its open, the first menu or title it showed,
     * or the member's last input. Its sign of life toward the member's share of video sessions.
     */
    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $idleSince;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $updatedAt;
}
