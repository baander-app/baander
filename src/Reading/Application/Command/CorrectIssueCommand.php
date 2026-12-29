<?php

declare(strict_types=1);

namespace App\Reading\Application\Command;

use App\Shared\Domain\Model\PublicId;

/** Corrects what names an issue, the title it belongs to, or both; without either, confirms what names it. */
final readonly class CorrectIssueCommand
{
    /**
     * @param PublicId|null $publication         the title of the same library to move the issue to
     * @param string|null   $newPublicationTitle a title of its own in place of an existing one
     */
    public function __construct(
        public PublicId $issue,
        public IssueDesignationChange $designation = new IssueDesignationChange(),
        public ?PublicId $publication = null,
        public ?string $newPublicationTitle = null,
    ) {
    }
}
