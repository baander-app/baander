<?php

declare(strict_types=1);

namespace App\UserPreference\Infrastructure\Doctrine\Repository;

use App\Shared\Application\Exception\ConflictException;
use App\Shared\Domain\Model\Uuid;
use App\UserPreference\Domain\Model\SeriesSubtitlePreference;
use App\UserPreference\Domain\Model\SubtitleChoice;
use App\UserPreference\Domain\Repository\SeriesSubtitlePreferenceRepositoryInterface;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

final readonly class SeriesSubtitlePreferenceRepository implements SeriesSubtitlePreferenceRepositoryInterface
{
    public function __construct(private Connection $connection)
    {
    }

    /**
     * Reads the current database row on every call.
     * @phpstan-impure
     */
    public function find(Uuid $userId, Uuid $seriesId): SeriesSubtitlePreference
    {
        $row = $this->connection->fetchAssociative(
            'SELECT mode, language, forced, sdh, title, version FROM member_series_subtitle_preferences WHERE user_id = :user AND series_id = :series',
            ['user' => $userId->toString(), 'series' => $seriesId->toString()],
        );
        if ($row === false) {
            return new SeriesSubtitlePreference(0, null);
        }
        $choice = $row['mode'] === 'inherit' ? null : ($row['mode'] === 'off' ? SubtitleChoice::off() : SubtitleChoice::track(
            (string) $row['language'],
            (bool) $row['forced'],
            (bool) $row['sdh'],
            $row['title'] === null ? null : (string) $row['title'],
        ));
        return new SeriesSubtitlePreference((int) $row['version'], $choice);
    }

    /** @phpstan-impure */
    public function save(Uuid $userId, Uuid $seriesId, SubtitleChoice $choice, int $expectedVersion): SeriesSubtitlePreference
    {
        $parameters = ['user' => $userId->toString(), 'series' => $seriesId->toString(), 'mode' => $choice->mode,
            'language' => $choice->language, 'forced' => $choice->forced, 'sdh' => $choice->sdh, 'title' => $choice->title];
        $types = ['forced' => $choice->forced === null ? ParameterType::NULL : ParameterType::BOOLEAN,
            'sdh' => $choice->sdh === null ? ParameterType::NULL : ParameterType::BOOLEAN];
        // ON CONFLICT keeps simultaneous first saves inside one statement without aborting the caller's transaction.
        if ($expectedVersion === 0) {
            $version = $this->connection->fetchOne(
                'INSERT INTO member_series_subtitle_preferences (user_id, series_id, mode, language, forced, sdh, title, version, created_at, updated_at)
                 VALUES (:user, :series, :mode, :language, :forced, :sdh, :title, 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
                 ON CONFLICT (user_id, series_id) DO NOTHING RETURNING version',
                $parameters,
                $types,
            );
        } else {
            // PostgreSQL rechecks this version fence after a concurrent writer releases its row lock.
            $version = $this->connection->fetchOne(
                'UPDATE member_series_subtitle_preferences SET mode = :mode, language = :language, forced = :forced, sdh = :sdh,
                 title = :title, version = version + 1, updated_at = CURRENT_TIMESTAMP
                 WHERE user_id = :user AND series_id = :series AND version = :version RETURNING version',
                $parameters + ['version' => $expectedVersion],
                $types,
            );
        }
        if ($version !== false) {
            return new SeriesSubtitlePreference((int) $version, $choice);
        }
        $current = $this->find($userId, $seriesId);
        if ($current->version === $expectedVersion + 1 && $current->choice?->equals($choice)) {
            return $current;
        }
        throw new ConflictException('The series subtitle preference changed.', ['currentVersion' => $current->version]);
    }

    /** @phpstan-impure */
    public function reset(Uuid $userId, Uuid $seriesId, int $expectedVersion): SeriesSubtitlePreference
    {
        // Retain a versioned tombstone: deleting the row would allow old versions after a new first save.
        $version = $this->connection->fetchOne(
            "UPDATE member_series_subtitle_preferences SET mode = 'inherit', language = NULL, forced = NULL, sdh = NULL,
             title = NULL, version = version + 1, updated_at = CURRENT_TIMESTAMP
             WHERE user_id = :user AND series_id = :series AND version = :version RETURNING version",
            ['user' => $userId->toString(), 'series' => $seriesId->toString(), 'version' => $expectedVersion],
        );
        if ($version !== false) {
            return new SeriesSubtitlePreference((int) $version, null);
        }
        $current = $this->find($userId, $seriesId);
        if ($current->choice === null && ($current->version === $expectedVersion + 1 || ($current->version === 0 && $expectedVersion === 0))) {
            return $current;
        }
        throw new ConflictException('The series subtitle preference changed.', ['currentVersion' => $current->version]);
    }
}
