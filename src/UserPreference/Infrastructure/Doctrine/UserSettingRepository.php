<?php

declare(strict_types=1);

namespace App\UserPreference\Infrastructure\Doctrine;

use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Doctrine\JsonSettingValue;
use App\UserPreference\Application\Exception\PreferenceVersionConflict;
use App\UserPreference\Application\Port\UserSettingStoreInterface;
use App\UserPreference\Application\Port\VersionedPreferenceStoreInterface;
use App\UserPreference\Application\Settings\VersionedPreference;
use Doctrine\DBAL\Connection;

/**
 * Reads choices and preference snapshots afresh so a long-running worker sees changes.
 *
 * Scalar writes join the caller's transaction. Versioned writes save the snapshot and
 * history atomically on the same connection, nesting inside any caller transaction.
 */
final class UserSettingRepository implements UserSettingStoreInterface, VersionedPreferenceStoreInterface
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    public function findAll(Uuid $userId): array
    {
        $choices = [];
        $rows = $this->connection->fetchAllKeyValue(
            'SELECT key, value FROM user_settings WHERE user_id = :user_id AND version IS NULL ORDER BY key',
            ['user_id' => $userId->toString()],
        );
        foreach ($rows as $key => $json) {
            $choices[(string) $key] = JsonSettingValue::decode($json, 'user setting');
        }

        return $choices;
    }

    public function find(Uuid $userId, string $key): mixed
    {
        $json = $this->connection->fetchOne(
            'SELECT value FROM user_settings WHERE user_id = :user_id AND key = :key AND version IS NULL',
            ['user_id' => $userId->toString(), 'key' => $key],
        );

        return $json === false ? null : JsonSettingValue::decode($json, 'user setting');
    }

    public function save(Uuid $userId, string $key, bool|int|string $value): void
    {
        $versioned = array_any(
            VersionedPreference::cases(),
            static fn (VersionedPreference $preference): bool => $preference->key() === $key,
        );
        if ($versioned) {
            throw new \InvalidArgumentException('Versioned preferences require an expected revision.');
        }

        $changed = $this->connection->executeStatement(
            'INSERT INTO user_settings (user_id, key, value) VALUES (:user_id, :key, CAST(:value AS jsonb))
             ON CONFLICT (user_id, key) DO UPDATE SET value = EXCLUDED.value, updated_at = now()
             WHERE user_settings.version IS NULL',
            [
                'user_id' => $userId->toString(),
                'key' => $key,
                'value' => JsonSettingValue::encode($value),
            ],
        );
        if ($changed === 0) {
            throw new \InvalidArgumentException('Versioned preferences require an expected revision.');
        }
    }

    public function delete(Uuid $userId, string $key): void
    {
        $this->connection->executeStatement(
            'DELETE FROM user_settings WHERE user_id = :user_id AND key = :key AND version IS NULL',
            ['user_id' => $userId->toString(), 'key' => $key],
        );
    }

    public function findVersioned(Uuid $userId, VersionedPreference $preference): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT value, version FROM user_settings WHERE user_id = :user_id AND key = :key AND version IS NOT NULL',
            ['user_id' => $userId->toString(), 'key' => $preference->key()],
        );
        if ($row === false) {
            return null;
        }

        $payload = JsonSettingValue::decode($row['value'], 'versioned preference');
        if (!is_array($payload)) {
            throw new \UnexpectedValueException('A versioned preference must contain a structured payload.');
        }

        return ['payload' => $payload, 'version' => (int) $row['version']];
    }

    public function saveVersioned(Uuid $userId, VersionedPreference $preference, array $payload, int $expectedVersion): int
    {
        if ($expectedVersion < 0) {
            throw new \InvalidArgumentException('The expected version must be nonnegative.');
        }

        return $this->connection->transactional(function (Connection $connection) use ($userId, $preference, $payload, $expectedVersion): int {
            $parameters = [
                'user_id' => $userId->toString(),
                'key' => $preference->key(),
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            ];
            if ($expectedVersion === 0) {
                // The primary key also serializes simultaneous first saves.
                $version = $connection->fetchOne(
                    'INSERT INTO user_settings (user_id, key, value, version)
                     VALUES (:user_id, :key, CAST(:payload AS jsonb), 1)
                     ON CONFLICT (user_id, key) DO NOTHING RETURNING version',
                    $parameters,
                );
            } else {
                $parameters['expected_version'] = $expectedVersion;
                // PostgreSQL rechecks this predicate after waiting for a concurrent writer.
                $version = $connection->fetchOne(
                    'UPDATE user_settings SET value = CAST(:payload AS jsonb), version = version + 1, updated_at = CURRENT_TIMESTAMP
                     WHERE user_id = :user_id AND key = :key AND version = :expected_version RETURNING version',
                    $parameters,
                );
            }

            if ($version === false) {
                $currentVersion = $connection->fetchOne(
                    'SELECT version FROM user_settings WHERE user_id = :user_id AND key = :key',
                    ['user_id' => $userId->toString(), 'key' => $preference->key()],
                );
                throw new PreferenceVersionConflict($currentVersion === false ? 0 : (int) $currentVersion);
            }

            $connection->executeStatement(
                'INSERT INTO preference_history (id, user_id, preference_type, version, payload, created_at)
                 VALUES (:id, :user_id, :preference_type, :version, CAST(:payload AS jsonb), CURRENT_TIMESTAMP)',
                [
                    'id' => Uuid::generate()->toString(),
                    'user_id' => $userId->toString(),
                    'preference_type' => $preference->value,
                    'version' => (int) $version,
                    'payload' => $parameters['payload'],
                ],
            );

            return (int) $version;
        });
    }
}
