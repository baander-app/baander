<?php

declare(strict_types=1);

namespace App\UserPreference\Domain\Model;

use App\Shared\Domain\Model\PublicId;

final readonly class EqProfileRecovery
{
    /** @param array{publicId: string, name: string, icon: string, deviceId: string|null, payload: array<array-key, mixed>, isDefault: bool, sortOrder: int, version: int, createdAt: string, updatedAt: string} $response */
    public function __construct(
        public string $fingerprint,
        public PublicId $profileId,
        public array $response,
    ) {}
}
