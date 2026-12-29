<?php

declare(strict_types=1);

namespace App\Reading\Application\DTO;

use App\Shared\Domain\Model\Uuid;

final readonly class FiledIssueFile
{
    /**
     * @param bool       $keepsCover    whether a stored copy uses the cover that came with the file
     * @param list<Uuid> $formerCovers  images that no copy uses any more
     */
    public function __construct(
        public IssueFileOutcome $outcome,
        public bool $keepsCover = false,
        public array $formerCovers = [],
    ) {
    }
}
