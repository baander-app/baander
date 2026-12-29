<?php

declare(strict_types=1);

namespace App\Reading\Application\Command;

use App\Shared\Domain\Model\PublicId;

/** Makes a file of an issue an issue of its own. */
final readonly class SeparateIssueCopyCommand
{
    public function __construct(public PublicId $issue, public PublicId $copy)
    {
    }
}
