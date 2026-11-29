<?php

declare(strict_types=1);

namespace App\UserPreference\Application\Port;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

/** @phpstan-type AssignmentData array{publicId:string,devicePublicId:string,outputKey:string,label:string,profilePublicId:string,createdAt:string,updatedAt:string} */
interface EqOutputAssignmentPortInterface
{
    /** @return list<AssignmentData> */
    public function listAssignments(Uuid $userId): array;
    /** @return AssignmentData */
    public function getAssignment(Uuid $userId, PublicId $id): array;
    /** @return AssignmentData */
    public function createAssignment(Uuid $userId, PublicId $devicePublicId, string $outputKey, string $label, PublicId $profilePublicId): array;
    /** @return AssignmentData */
    public function updateAssignment(Uuid $userId, PublicId $id, ?string $label, ?PublicId $profilePublicId, ?string $outputKey = null): array;
    public function deleteAssignment(Uuid $userId, PublicId $id): void;
}
