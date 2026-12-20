<?php

declare(strict_types=1);

namespace App\Download\Application\Command;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

/** A member renames a preset of one of their devices, or marks or unmarks it as the device's default. */
final readonly class ChangeDownloadPresetCommand
{
    /**
     * @param ?string $name null to keep the name
     * @param ?bool $isDefault null to keep the mark
     */
    public function __construct(
        public Uuid $member,
        public PublicId $device,
        public PublicId $preset,
        public ?string $name,
        public ?bool $isDefault,
    ) {
    }
}
