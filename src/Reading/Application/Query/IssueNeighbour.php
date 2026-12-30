<?php

declare(strict_types=1);

namespace App\Reading\Application\Query;

use App\Reading\Domain\ValueObject\IssueDesignation;

/** The issue before or after another one of its title. */
final readonly class IssueNeighbour
{
    public function __construct(
        public string $publicId,
        public IssueDesignation $designation,
    ) {
    }
}
