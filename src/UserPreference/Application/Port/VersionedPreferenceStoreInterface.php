<?php

declare(strict_types=1);

namespace App\UserPreference\Application\Port;

use App\Shared\Domain\Model\Uuid;
use App\UserPreference\Application\Settings\VersionedPreference;

interface VersionedPreferenceStoreInterface
{
    /** @return array{payload: array<string, mixed>, version: int}|null */
    public function findVersioned(Uuid $userId, VersionedPreference $preference): ?array;

    /** @param array<string, mixed> $payload */
    public function saveVersioned(Uuid $userId, VersionedPreference $preference, array $payload, int $expectedVersion): int;
}
