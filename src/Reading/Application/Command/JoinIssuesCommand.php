<?php

declare(strict_types=1);

namespace App\Reading\Application\Command;

use App\Shared\Domain\Model\PublicId;

/** Makes the files of the joined issue copies of the other one, which stays. */
final readonly class JoinIssuesCommand
{
    public function __construct(public PublicId $issue, public PublicId $joined)
    {
    }
}
