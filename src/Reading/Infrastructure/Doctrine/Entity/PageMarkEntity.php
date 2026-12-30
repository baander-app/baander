<?php

declare(strict_types=1);

namespace App\Reading\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/** A member's bookmark of a page, or with a passage a highlight. The foreign keys to users and issues are declared by ReadingForeignKeys. */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'page_marks')]
#[ORM\UniqueConstraint(name: 'uniq_page_marks_public_id', columns: ['public_id'])]
#[ORM\UniqueConstraint(name: 'uniq_page_marks_user_id_issue_id_page', columns: ['user_id', 'issue_id', 'page'], options: ['where' => '(color IS NULL)'])]
#[ORM\Index(name: 'idx_page_marks_user_id_issue_id', columns: ['user_id', 'issue_id'])]
#[ORM\Index(name: 'idx_page_marks_issue_id', columns: ['issue_id'])]
class PageMarkEntity
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'uuid')]
        #[ORM\GeneratedValue(strategy: 'NONE')]
        private Uuid $id,

        #[ORM\Column(type: 'text')]
        private string $publicId,

        #[ORM\Column(type: 'uuid')]
        private Uuid $userId,

        #[ORM\Column(type: 'uuid')]
        private Uuid $issueId,

        /** Past the end of the issue when a shorter file took the place of the one that was marked. */
        #[ORM\Column(type: 'integer')]
        private int $page,

        #[ORM\Column(type: 'text', nullable: true)]
        private ?string $note,

        #[ORM\Column(type: 'text', nullable: true)]
        private ?string $text,

        /** Null for a bookmark, as are the text and the lines. */
        #[ORM\Column(type: 'text', nullable: true)]
        private ?string $color,

        /** @var list<array{int, int, int, int}>|null */
        #[ORM\Column(type: 'json', nullable: true, options: ['jsonb' => true])]
        private ?array $lines,

        #[ORM\Column(type: 'datetime_immutable')]
        private DateTimeImmutable $createdAt,

        #[ORM\Column(type: 'datetime_immutable')]
        private DateTimeImmutable $updatedAt,
    ) {
    }
}
