<?php

declare(strict_types=1);

namespace App\Reading\Domain\Model;

use App\Reading\Domain\ValueObject\IssueDesignation;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

final class IssueState
{
    public function __construct(
        public readonly Uuid $id,
        public readonly PublicId $publicId,
        /** That of the publication: an issue moves within its library only. */
        public readonly Uuid $libraryId,
        public Uuid $publicationId,
        public IssueDesignation $designation,
        public bool $designationLocked,
        public bool $publicationLocked,
        public readonly DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
    ) {
    }
}
