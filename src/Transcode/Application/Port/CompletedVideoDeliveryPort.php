<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port;

use App\Shared\Domain\Model\PublicId;
use App\Transcode\Application\DTO\MediaTrack;

/**
 * Completed video artifacts behind signed URLs. Every method re-checks that the artifact's owner may
 * still play its video: through their own libraries, or, for a URL that names a party, through that
 * party's playback grant.
 */
interface CompletedVideoDeliveryPort
{
    /** Retain sealed media until the signed capability expires; missing media returns false. */
    public function grant(PublicId $jobId, int $generation, int $expiresAt, ?PublicId $party = null): bool;

    public function master(PublicId $jobId, int $generation, int $expiresAt, ?PublicId $party = null): ?string;

    public function playlist(PublicId $jobId, int $generation, MediaTrack $track, int $expiresAt, ?PublicId $party = null): ?string;

    /** Resolve only a sealed, granted file; null index selects the track initialization file. */
    public function path(PublicId $jobId, int $generation, MediaTrack $track, ?int $index, int $expiresAt, ?PublicId $party = null): ?string;
}
