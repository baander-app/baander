<?php

declare(strict_types=1);

namespace App\Reading\Application\Command;

use App\Shared\Domain\Model\PublicId;

final readonly class RenamePublicationCommand
{
    public function __construct(public PublicId $publication, public string $title)
    {
    }
}
