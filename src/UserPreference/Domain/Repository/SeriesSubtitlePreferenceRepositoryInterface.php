<?php

declare(strict_types=1);

namespace App\UserPreference\Domain\Repository;

use App\Shared\Domain\Model\Uuid;
use App\UserPreference\Domain\Model\SeriesSubtitlePreference;
use App\UserPreference\Domain\Model\SubtitleChoice;

interface SeriesSubtitlePreferenceRepositoryInterface
{
    /**
     * Reads the current database row on every call.
     * @phpstan-impure
     */
    public function find(Uuid $userId, Uuid $seriesId): SeriesSubtitlePreference;

    /** @phpstan-impure */
    public function save(Uuid $userId, Uuid $seriesId, SubtitleChoice $choice, int $expectedVersion): SeriesSubtitlePreference;

    /** @phpstan-impure */
    public function reset(Uuid $userId, Uuid $seriesId, int $expectedVersion): SeriesSubtitlePreference;
}
