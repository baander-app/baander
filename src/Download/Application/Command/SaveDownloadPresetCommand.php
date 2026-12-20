<?php

declare(strict_types=1);

namespace App\Download\Application\Command;

use App\Download\Domain\Model\PresetChoices;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

/** A member saves download choices as a named preset for one of their devices. */
final readonly class SaveDownloadPresetCommand
{
    public function __construct(
        public Uuid $member,
        public PublicId $device,
        public string $name,
        public PresetChoices $choices,
        public bool $isDefault,
    ) {
    }
}
