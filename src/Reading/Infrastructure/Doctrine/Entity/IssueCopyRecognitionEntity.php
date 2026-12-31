<?php

declare(strict_types=1);

namespace App\Reading\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * How far the recognition of a file's pages without text is. It lives beside the copy rather than in it, so
 * that no client reads an issue again after each page. The foreign key is declared by ReadingForeignKeys.
 *
 * Read-only for the unit of work: PageRecognitionStore writes the rows with single statements, and the
 * mapping only declares the table to the schema tooling.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'issue_copy_recognitions')]
class IssueCopyRecognitionEntity
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    #[ORM\GeneratedValue(strategy: 'NONE')]
    public Uuid $copyId;

    /** The last page that was looked at. */
    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    public int $page;

    /** How often the page behind it ran out of time or memory. */
    #[ORM\Column(type: 'smallint', options: ['default' => 0])]
    public int $attempts;

    /** When the file is tried again. */
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    public ?DateTimeImmutable $retryAt;
}
