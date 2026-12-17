<?php

declare(strict_types=1);

namespace App\Download\Application\Command;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

/** A member deletes one of their downloads: the work on it, or the server's copy of its file. */
final readonly class CancelDownloadCommand
{
    public function __construct(
        public Uuid $member,
        public PublicId $download,
    ) {
    }
}
