<?php

declare(strict_types=1);

namespace App\Reading\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/** Where a member stands in an issue. The foreign keys to users and issues are declared by ReadingForeignKeys. */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'reading_positions')]
#[ORM\Index(name: 'idx_reading_positions_issue_id', columns: ['issue_id'])]
class ReadingPositionEntity
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'uuid')]
        #[ORM\GeneratedValue(strategy: 'NONE')]
        private Uuid $userId,

        #[ORM\Id]
        #[ORM\Column(type: 'uuid')]
        #[ORM\GeneratedValue(strategy: 'NONE')]
        private Uuid $issueId,

        /** Null once the issue was read, so that it opens at its first page. */
        #[ORM\Column(type: 'integer', nullable: true)]
        private ?int $page,

        /** When the member's device reported this state; an older report changes nothing. */
        #[ORM\Column(type: 'datetime_immutable')]
        private DateTimeImmutable $observedAt,

        #[ORM\Column(type: 'datetime_immutable', nullable: true)]
        private ?DateTimeImmutable $readAt,
    ) {
    }
}
