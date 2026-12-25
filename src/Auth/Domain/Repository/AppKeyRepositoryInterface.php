<?php

declare(strict_types=1);

namespace App\Auth\Domain\Repository;

use App\Auth\Domain\Model\AppKey;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

interface AppKeyRepositoryInterface
{
    /** @return list<AppKey> the member's keys, newest first */
    public function forUser(Uuid $userId): array;

    public function findByHash(string $hash): ?AppKey;

    public function countForUser(Uuid $userId): int;

    public function add(AppKey $key): void;

    /** @return bool false when the member has no key with this ID */
    public function delete(Uuid $userId, PublicId $publicId): bool;

    public function deleteAllForUser(Uuid $userId): void;

    /** Writes the time only when the stored one is older than $staleBefore, so concurrent requests write it once. */
    public function recordUse(Uuid $id, DateTimeImmutable $at, DateTimeImmutable $staleBefore): void;
}
