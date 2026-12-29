<?php

declare(strict_types=1);

namespace App\Reading\Domain\ValueObject;

/** The title as the file name writes it, never empty, and what the name says of the issue. */
final readonly class ParsedIssueName
{
    public function __construct(
        public string $title,
        public IssueDesignation $designation,
    ) {}

    public function hasIssue(): bool
    {
        return !$this->designation->isEmpty();
    }
}
