<?php

declare(strict_types=1);

namespace App\Download\Infrastructure\Revocation;

use App\Shared\Application\Port\LibraryAccessRevocationParticipantInterface;
use App\Shared\Domain\Model\Uuid;

/**
 * A download the member can still reach through another of their libraries stays untouched,
 * because eligibility is re-read per video after the membership is deleted.
 */
final readonly class DownloadLibraryAccessRevocation implements LibraryAccessRevocationParticipantInterface
{
    public function __construct(
        private DownloadRevocation $revocation,
    ) {
    }

    public function libraryAccessRevoked(Uuid $userId, Uuid $libraryId): void
    {
        $this->revocation->withdrawIneligible($userId);
    }
}
