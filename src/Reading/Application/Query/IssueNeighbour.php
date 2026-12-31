<?php

declare(strict_types=1);

namespace App\Reading\Application\Query;

use App\Reading\Domain\ValueObject\IssueDesignation;
use App\Reading\Domain\ValueObject\IssueKind;

/** The issue before or after another one of its title. */
final readonly class IssueNeighbour
{
    public function __construct(
        public string $publicId,
        public IssueKind $kind,
        public IssueDesignation $designation,
    ) {
    }
}
