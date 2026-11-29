<?php

declare(strict_types=1);

namespace App\UserPreference\Infrastructure;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Application\Port\TransactionPortInterface;
use App\UserPreference\Application\Exception\EqDeviceProfileLimitReached;
use App\UserPreference\Application\Exception\EqDeviceProfileNotFound;
use App\UserPreference\Application\Exception\EqDefaultProfileProtected;
use App\UserPreference\Application\Exception\EqProfileNameConflict;
use App\UserPreference\Application\Exception\EqProfileRecoveryConflict;
use App\UserPreference\Application\Exception\EqProfileRecoveryDeleted;
use App\UserPreference\Domain\Model\EqProfileRecovery;
use App\UserPreference\Application\Port\EqDeviceProfilePortInterface;
use App\UserPreference\Application\UserPreferenceLimits;
use App\UserPreference\Domain\Model\EqDeviceProfile;
use App\UserPreference\Domain\Repository\EqDeviceProfileRepositoryInterface;

/**
 * @phpstan-import-type ProfileData from EqDeviceProfilePortInterface
 */
final class EqDeviceProfileAdapter implements EqDeviceProfilePortInterface
{
    public function __construct(
        private readonly EqDeviceProfileRepositoryInterface $repository,
        private readonly TransactionPortInterface $transaction,
    ) {}

    /**
     * @return array<int, ProfileData>
     */
    public function listProfiles(Uuid $userId): array
    {
        $models = $this->repository->findByUserId($userId);

        return array_map(fn(EqDeviceProfile $m) => $this->toArray($m), $models);
    }

    /**
     * @return ProfileData
     */
    public function getProfile(Uuid $userId, PublicId $profileId): array
    {
        $model = $this->requireOwnedProfile($userId, $profileId);

        return $this->toArray($model);
    }

    /**
     * @param array<array-key, mixed> $payload
     * @return ProfileData
     *
     * @throws EqDeviceProfileLimitReached when the user already keeps the most profiles allowed
     */
    public function createProfile(
        Uuid $userId,
        string $name,
        string $icon,
        ?string $deviceId,
        array $payload,
        bool $isDefault = false,
        ?Uuid $recoveryKey = null,
    ): array {
        return $this->transaction->run(function () use ($userId, $name, $icon, $deviceId, $payload, $isDefault, $recoveryKey): array {
            $this->repository->lockUserProfiles($userId);
            $fingerprint = self::fingerprint([$name, $icon, $deviceId, $payload, $isDefault]);
            if ($recoveryKey !== null) {
                $recovery = $this->repository->findRecovery($userId, $recoveryKey);
                if ($recovery !== null) {
                    if ($recovery->fingerprint !== $fingerprint) {
                        throw new EqProfileRecoveryConflict();
                    }
                    if ($this->repository->findByPublicId($recovery->profileId) === null) {
                        throw new EqProfileRecoveryDeleted();
                    }

                    return $recovery->response;
                }
            }
            $existing = $this->repository->findByUserId($userId);
            if (count($existing) >= UserPreferenceLimits::EQ_PROFILES_PER_USER) {
                throw new EqDeviceProfileLimitReached();
            }
            self::requireAvailableName($existing, $name);
            $model = EqDeviceProfile::create(
                userId: $userId,
                name: $name,
                icon: $icon,
                deviceId: $deviceId,
                payload: $payload,
                isDefault: $isDefault,
                sortOrder: self::nextSortOrder($existing),
            );
            $this->repository->save($model);
            $response = $this->toArray($model);
            if ($recoveryKey !== null) {
                $this->repository->saveRecovery($userId, $recoveryKey, new EqProfileRecovery($fingerprint, $model->getPublicId(), $response));
            }

            return $response;
        });
    }

    /** @param array<array-key, mixed> $value */
    private static function fingerprint(array $value): string
    {
        $normalize = static function (mixed $item) use (&$normalize): mixed {
            if (!is_array($item)) {
                return $item;
            }
            if (!array_is_list($item)) {
                ksort($item);
            }

            return array_map($normalize, $item);
        };

        $json = json_encode($normalize($value), JSON_THROW_ON_ERROR);

        return hash('sha256', $json);
    }

    /** @param list<EqDeviceProfile> $profiles */
    private static function requireAvailableName(array $profiles, string $name, ?PublicId $except = null): void
    {
        foreach ($profiles as $profile) {
            if ($profile->getName() === $name && ($except === null || $profile->getPublicId()->toString() !== $except->toString())) {
                throw new EqProfileNameConflict();
            }
        }
    }

    /** @param array<EqDeviceProfile> $profiles */
    private static function nextSortOrder(array $profiles): int
    {
        return array_reduce(
            $profiles,
            static fn(int $next, EqDeviceProfile $profile): int => max($next, $profile->getSortOrder() + 1),
            0,
        );
    }

    /**
     * @param array<array-key, mixed>|null $payload
     * @return ProfileData
     */
    public function updateProfile(
        Uuid $userId,
        PublicId $profileId,
        ?string $name,
        ?string $icon,
        ?string $deviceId,
        ?array $payload,
        ?int $sortOrder,
        ?int $baselineRevision = null,
    ): array {
        return $this->transaction->run(function () use ($userId, $profileId, $name, $icon, $deviceId, $payload, $sortOrder, $baselineRevision): array {
            $this->repository->lockUserProfiles($userId);
            $model = $this->requireOwnedProfile($userId, $profileId);
            $superseded = $baselineRevision !== null && $baselineRevision !== $model->getVersion();
            if ($name !== null) {
                self::requireAvailableName($this->repository->findByUserId($userId), $name, $profileId);
            }
            $model->updateDetails(
                name: $name,
                icon: $icon,
                deviceId: $deviceId,
                payload: $payload,
                sortOrder: $sortOrder,
            );
            $this->repository->save($model);

            return [...$this->toArray($model), 'superseded' => $superseded];
        });
    }

    public function deleteProfile(Uuid $userId, PublicId $profileId): void
    {
        $this->transaction->run(function () use ($userId, $profileId): void {
            $this->repository->lockUserProfiles($userId);
            $model = $this->requireOwnedProfile($userId, $profileId);
            if ($model->isDefault()) {
                throw new EqDefaultProfileProtected();
            }
            $this->repository->delete($model);
        });
    }

    public function activateProfile(Uuid $userId, PublicId $profileId): array
    {
        $this->requireOwnedProfile($userId, $profileId);

        return ['activeProfileId' => $profileId->toString()];
    }

    private function requireOwnedProfile(Uuid $userId, PublicId $profileId): EqDeviceProfile
    {
        $profile = $this->repository->findByPublicId($profileId);
        if ($profile === null || !$profile->getUserId()->equals($userId)) {
            throw new EqDeviceProfileNotFound();
        }

        return $profile;
    }

    /**
     * @return ProfileData|null
     */
    public function findProfileByDeviceId(Uuid $userId, string $deviceId): ?array
    {
        $model = $this->repository->findByDeviceId($userId, $deviceId);

        return $model !== null ? $this->toArray($model) : null;
    }

    /**
     * @return ProfileData
     */
    private function toArray(EqDeviceProfile $m): array
    {
        return [
            'publicId' => $m->getPublicId()->toString(),
            'name' => $m->getName(),
            'icon' => $m->getIcon(),
            'deviceId' => $m->getDeviceId(),
            'payload' => $m->getPayload(),
            'isDefault' => $m->isDefault(),
            'sortOrder' => $m->getSortOrder(),
            'version' => $m->getVersion(),
            'createdAt' => $m->getCreatedAt()->format('Y-m-d\\TH:i:s.uP'),
            'updatedAt' => $m->getUpdatedAt()->format('Y-m-d\\TH:i:s.uP'),
        ];
    }
}
