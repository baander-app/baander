<?php

declare(strict_types=1);

namespace App\Download\Domain\Repository;

use App\Download\Domain\Model\DownloadPreset;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

interface DownloadPresetRepositoryInterface
{
    public function add(DownloadPreset $preset): void;

    public function findByPublicId(PublicId $publicId): ?DownloadPreset;

    /** @return list<DownloadPreset> the member's presets for the device, oldest first */
    public function findOnDevice(Uuid $userId, PublicId $devicePublicId): array;

    public function findOneOnDevice(Uuid $userId, PublicId $devicePublicId, PublicId $publicId): ?DownloadPreset;

    /** Writes a preset's name, choices and default mark. */
    public function save(DownloadPreset $preset): void;

    public function remove(DownloadPreset $preset): void;

    /**
     * Holds the member's presets for the device until the transaction ends. Every write to them
     * takes it first, so a check of their names and default sees no concurrent write.
     */
    public function lockDevice(Uuid $userId, PublicId $devicePublicId): void;
}
