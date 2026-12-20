<?php

declare(strict_types=1);

namespace App\Download\Application\Command;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

/** A member's device confirms it holds a download's prepared file, by the file's SHA-256. */
final readonly class ConfirmDownloadFetchCommand
{
    public function __construct(
        public Uuid $member,
        public PublicId $download,
        public string $sha256,
    ) {
    }
}
