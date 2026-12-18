<?php

declare(strict_types=1);

namespace App\UserPreference\Infrastructure\Doctrine\Repository;

use App\Shared\Application\Exception\ConflictException;
use App\Shared\Domain\Model\Uuid;
use App\UserPreference\Domain\Model\AudioChoice;
use App\UserPreference\Domain\Model\SeriesAudioPreference;
use App\UserPreference\Domain\Repository\SeriesAudioPreferenceRepositoryInterface;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

final readonly class SeriesAudioPreferenceRepository implements SeriesAudioPreferenceRepositoryInterface
{
    public function __construct(private Connection $connection)
    {
    }

    /**
     * Reads the current database row on every call.
     * @phpstan-impure
     */
    public function find(Uuid $userId, Uuid $seriesId): SeriesAudioPreference
    {
        $row = $this->connection->fetchAssociative(
            'SELECT mode, language, channels, commentary, version FROM member_series_audio_preferences WHERE user_id = :user AND series_id = :series',
            ['user' => $userId->toString(), 'series' => $seriesId->toString()],
        );
        if ($row === false) {
            return new SeriesAudioPreference(0, null);
        }
        $choice = $row['mode'] === 'inherit' ? null : AudioChoice::track(
            (string) $row['language'],
            (int) $row['channels'],
            (bool) $row['commentary'],
        );
        return new SeriesAudioPreference((int) $row['version'], $choice);
    }

    /** @phpstan-impure */
    public function save(Uuid $userId, Uuid $seriesId, AudioChoice $choice, int $expectedVersion): SeriesAudioPreference
    {
        $parameters = ['user' => $userId->toString(), 'series' => $seriesId->toString(), 'mode' => 'track',
            'language' => $choice->language, 'channels' => $choice->channels, 'commentary' => $choice->commentary];
        $types = ['channels' => ParameterType::INTEGER, 'commentary' => ParameterType::BOOLEAN];
        // ON CONFLICT keeps simultaneous first saves inside one statement without aborting the caller's transaction.
        if ($expectedVersion === 0) {
            $version = $this->connection->fetchOne(
                'INSERT INTO member_series_audio_preferences (user_id, series_id, mode, language, channels, commentary, version, created_at, updated_at)
                 VALUES (:user, :series, :mode, :language, :channels, :commentary, 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
                 ON CONFLICT (user_id, series_id) DO NOTHING RETURNING version',
                $parameters,
                $types,
            );
        } else {
            // PostgreSQL rechecks this version fence after a concurrent writer releases its row lock.
            $version = $this->connection->fetchOne(
                'UPDATE member_series_audio_preferences SET mode = :mode, language = :language, channels = :channels,
                 commentary = :commentary, version = version + 1, updated_at = CURRENT_TIMESTAMP
                 WHERE user_id = :user AND series_id = :series AND version = :version RETURNING version',
                $parameters + ['version' => $expectedVersion],
                $types,
            );
        }
        if ($version !== false) {
            return new SeriesAudioPreference((int) $version, $choice);
        }
        $current = $this->find($userId, $seriesId);
        if ($current->version === $expectedVersion + 1 && $current->choice?->equals($choice)) {
            return $current;
        }
        throw new ConflictException('The series audio preference changed.', ['currentVersion' => $current->version]);
    }

    /** @phpstan-impure */
    public function reset(Uuid $userId, Uuid $seriesId, int $expectedVersion): SeriesAudioPreference
    {
        // Retain a versioned tombstone: deleting the row would allow old versions after a new first save.
        $version = $this->connection->fetchOne(
            "UPDATE member_series_audio_preferences SET mode = 'inherit', language = NULL, channels = NULL, commentary = NULL,
             version = version + 1, updated_at = CURRENT_TIMESTAMP
             WHERE user_id = :user AND series_id = :series AND version = :version RETURNING version",
            ['user' => $userId->toString(), 'series' => $seriesId->toString(), 'version' => $expectedVersion],
        );
        if ($version !== false) {
            return new SeriesAudioPreference((int) $version, null);
        }
        $current = $this->find($userId, $seriesId);
        if ($current->choice === null && ($current->version === $expectedVersion + 1 || ($current->version === 0 && $expectedVersion === 0))) {
            return $current;
        }
        throw new ConflictException('The series audio preference changed.', ['currentVersion' => $current->version]);
    }
}
