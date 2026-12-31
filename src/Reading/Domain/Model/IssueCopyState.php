<?php

declare(strict_types=1);

namespace App\Reading\Domain\Model;

use App\Reading\Domain\ValueObject\IssueContents;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

final class IssueCopyState
{
    public function __construct(
        public readonly Uuid $id,
        public readonly PublicId $publicId,
        public Uuid $issueId,
        public readonly Uuid $libraryId,
        public string $path,
        public string $relativePath,
        public string $hash,
        public int $size,
        /** Whether the file says which issue it is, by its name or by itself. */
        public bool $nameRead,
        public IssueContents $contents,
        public readonly DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
    ) {
    }
}
