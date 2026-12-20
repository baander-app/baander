<?php

declare(strict_types=1);

namespace App\Download\Application\Command;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

/** A member deletes a preset of one of their devices. */
final readonly class DeleteDownloadPresetCommand
{
    public function __construct(
        public Uuid $member,
        public PublicId $device,
        public PublicId $preset,
    ) {
    }
}
