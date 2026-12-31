<?php

declare(strict_types=1);

namespace App\Reading\Application\Command;

use App\Shared\Domain\Model\PublicId;

/** Names a title, sets the direction it is read in, or both. Null leaves one as it is. */
final readonly class RenamePublicationCommand
{
    public function __construct(public PublicId $publication, public ?string $title, public ?bool $rightToLeft = null)
    {
    }
}
