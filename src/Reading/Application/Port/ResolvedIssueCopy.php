<?php

declare(strict_types=1);

namespace App\Reading\Application\Port;

use App\Reading\Domain\ValueObject\CopyCondition;
use App\Shared\Domain\Model\Uuid;

/** The file that stands for an issue. */
final readonly class ResolvedIssueCopy
{
    /** @param int $pageCount 0 unless the file is readable */
    public function __construct(
        public Uuid $id,
        public Uuid $libraryId,
        public string $path,
        public string $hash,
        public int $pageCount,
        public CopyCondition $condition,
        public bool $hasText,
    ) {
    }
}
