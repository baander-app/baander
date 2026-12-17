<?php

declare(strict_types=1);

namespace App\Download\Domain\Model;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

/**
 * Internal state for the DownloadPreset aggregate root.
 *
 * Only the aggregate root and its repository implementation use this class.
 */
final class DownloadPresetState
{
    public function __construct(
        public readonly Uuid $id,
        public readonly PublicId $publicId,
        public readonly Uuid $userId,
        public readonly PublicId $devicePublicId,
        public string $name,
        public PresetChoices $choices,
        public bool $isDefault,
        public readonly DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
    ) {
    }
}
