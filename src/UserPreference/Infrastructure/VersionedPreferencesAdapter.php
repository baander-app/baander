<?php

declare(strict_types=1);

namespace App\UserPreference\Infrastructure;

use App\Shared\Application\Service\SettingDefinitionRegistry;
use App\Shared\Domain\Model\Setting\SettingScope;
use App\Shared\Domain\Model\Setting\SettingValueType;
use App\Shared\Domain\Model\Uuid;
use App\UserPreference\Application\Port\AudioPreferencesPortInterface;
use App\UserPreference\Application\Port\LayoutPreferencesPortInterface;
use App\UserPreference\Application\Port\PlayerPreferencesPortInterface;
use App\UserPreference\Application\Port\VersionedPreferenceStoreInterface;
use App\UserPreference\Application\Settings\VersionedPreference;
use App\UserPreference\Domain\Model\PreferenceHistory;
use App\UserPreference\Domain\Repository\PreferenceHistoryRepositoryInterface;

final readonly class VersionedPreferencesAdapter implements
    AudioPreferencesPortInterface,
    LayoutPreferencesPortInterface,
    PlayerPreferencesPortInterface
{
    public function __construct(
        private VersionedPreference $preference,
        private VersionedPreferenceStoreInterface $store,
        private PreferenceHistoryRepositoryInterface $historyRepository,
        private SettingDefinitionRegistry $definitions,
    ) {
    }

    public function getSnapshotForUser(Uuid $userId): ?array
    {
        return $this->store->findVersioned($userId, $this->preference);
    }

    public function getForUser(Uuid $userId): ?array
    {
        return $this->getSnapshotForUser($userId)['payload'] ?? null;
    }

    public function getVersion(Uuid $userId): ?int
    {
        return $this->getSnapshotForUser($userId)['version'] ?? null;
    }

    public function saveForUser(Uuid $userId, array $payload, int $version): int
    {
        $definition = $this->definitions->require($this->preference->key(), SettingScope::User);
        if ($definition->type !== SettingValueType::Document || !$definition->allows($payload)) {
            throw new \InvalidArgumentException(sprintf('Setting "%s" requires a document payload.', $definition->key));
        }

        return $this->store->saveVersioned($userId, $this->preference, $payload, $version);
    }

    public function getHistory(Uuid $userId, int $limit = 20): array
    {
        $entries = $this->historyRepository->findByUserAndType($userId, $this->preference->value, $limit);

        return array_map(
            static fn (PreferenceHistory $entry): array => [
                'version' => $entry->getVersion(),
                'payload' => $entry->getPayload(),
                'created_at' => $entry->getCreatedAt()->format(\DATE_ATOM),
            ],
            $entries,
        );
    }

    public function rollbackTo(Uuid $userId, int $version): array
    {
        $historyEntry = $this->historyRepository->findByUserAndTypeAndVersion(
            $userId,
            $this->preference->value,
            $version,
        );
        if ($historyEntry === null) {
            throw new \InvalidArgumentException(sprintf('No history entry found for version %d.', $version));
        }

        $payload = $historyEntry->getPayload();
        $newVersion = $this->saveForUser($userId, $payload, $this->getVersion($userId) ?? 0);

        return ['payload' => $payload, 'version' => $newVersion];
    }
}
