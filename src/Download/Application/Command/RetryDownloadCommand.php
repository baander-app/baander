<?php

declare(strict_types=1);

namespace App\Download\Application\Command;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

/** A member asks for a failed download again. */
final readonly class RetryDownloadCommand
{
    public function __construct(
        public Uuid $member,
        public PublicId $download,
    ) {
    }
}
