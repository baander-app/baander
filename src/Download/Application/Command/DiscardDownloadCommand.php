<?php

declare(strict_types=1);

namespace App\Download\Application\Command;

use App\Shared\Domain\Model\PublicId;

/** An administrator discards any member's download: its work, or the server's copy of its file. */
final readonly class DiscardDownloadCommand
{
    public function __construct(
        public PublicId $download,
    ) {
    }
}
