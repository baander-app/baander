<?php

declare(strict_types=1);

namespace App\Reading\Application\DTO;

use App\Reading\Domain\ValueObject\IssueFileType;

/** The file that a member saves. */
final readonly class OriginalIssueFile
{
    /**
     * @param string        $path resolved, so that its extension can be another one
     * @param IssueFileType $type by the name that the file has in the library
     */
    public function __construct(public string $path, public IssueFileType $type)
    {
    }
}
