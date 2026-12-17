<?php

declare(strict_types=1);

namespace App\Download\Domain\Repository;

use App\Download\Domain\Model\DownloadPreset;
use App\Shared\Domain\Model\PublicId;

interface DownloadPresetRepositoryInterface
{
    public function add(DownloadPreset $preset): void;

    public function findByPublicId(PublicId $publicId): ?DownloadPreset;
}
