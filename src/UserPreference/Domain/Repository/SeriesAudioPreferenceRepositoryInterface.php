<?php

declare(strict_types=1);

namespace App\UserPreference\Domain\Repository;

use App\Shared\Domain\Model\Uuid;
use App\UserPreference\Domain\Model\AudioChoice;
use App\UserPreference\Domain\Model\SeriesAudioPreference;

interface SeriesAudioPreferenceRepositoryInterface
{
    /**
     * Reads the current database row on every call.
     * @phpstan-impure
     */
    public function find(Uuid $userId, Uuid $seriesId): SeriesAudioPreference;

    /** @phpstan-impure */
    public function save(Uuid $userId, Uuid $seriesId, AudioChoice $choice, int $expectedVersion): SeriesAudioPreference;

    /** @phpstan-impure */
    public function reset(Uuid $userId, Uuid $seriesId, int $expectedVersion): SeriesAudioPreference;
}
