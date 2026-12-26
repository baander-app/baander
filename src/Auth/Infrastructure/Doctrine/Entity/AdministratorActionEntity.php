<?php

declare(strict_types=1);

namespace App\Auth\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * Written and read only by AdministratorActionStore's statements, so no instance is ever managed;
 * the mapping keeps the table in schema comparison. The subject carries no foreign key, because the
 * record outlives the party, room or person.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'administrator_actions')]
#[ORM\Index(name: 'idx_administrator_actions_occurred_at', columns: ['occurred_at'])]
#[ORM\Index(name: 'idx_administrator_actions_actor_user_id', columns: ['actor_user_id'])]
#[ORM\Index(name: 'idx_administrator_actions_affected_user_id', columns: ['affected_user_id'])]
class AdministratorActionEntity
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    #[ORM\GeneratedValue(strategy: 'NONE')]
    private Uuid $id;

    #[ORM\Column(type: 'text')]
    private string $action;

    #[ORM\Column(name: 'occurred_at', type: 'datetime_immutable')]
    private DateTimeImmutable $occurredAt;

    #[ORM\Column(name: 'by_console', type: 'boolean')]
    private bool $byConsole;

    #[ORM\Column(name: 'actor_user_id', type: 'uuid', nullable: true)]
    private ?Uuid $actorUserId;

    #[ORM\Column(name: 'affected_user_id', type: 'uuid', nullable: true)]
    private ?Uuid $affectedUserId;

    #[ORM\Column(name: 'subject_public_id', type: 'public_id', nullable: true)]
    private ?PublicId $subjectPublicId;

    /** @var array<string, mixed> */
    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    private array $details;
}
