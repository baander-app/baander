<?php

declare(strict_types=1);

namespace App\Auth\Domain\Repository;

use App\Auth\Domain\Model\SubsonicCredential;
use App\Shared\Domain\Model\Uuid;

interface SubsonicCredentialRepositoryInterface
{
    public function findByUserId(Uuid $userId): ?SubsonicCredential;

    public function save(SubsonicCredential $credential): void;

    public function deleteByUserId(Uuid $userId): bool;
}
