<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port;

use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\Model\PublicId;
use App\Transcode\Application\DTO\PlaybackEndReason;
use App\Transcode\Application\Exception\RequestedQualityUnavailableException;
use App\Transcode\Domain\ValueObject\QualityTier;

interface PlaybackPortInterface extends PlaybackAccessInterface
{
    /**
     * A session that was cancelled or has failed is no longer held and is left out, also while its
     * job and runtime remain.
     *
     * @param list<PublicId> $jobIds
     * @return array<string, PublicId> This client's requested jobs mapped to the session public IDs it still holds.
     */
    public function findSessions(Uuid $videoId, string $requestId, array $jobIds): array;

    /**
     * Why this client holds none of the sessions of the named jobs any more.
     *
     * @param list<PublicId> $jobIds
     */
    public function endReason(Uuid $videoId, string $requestId, array $jobIds): PlaybackEndReason;

    /**
     * Records that the client still holds these sessions. A stream signing calls
     * it: a paused player sends no playback reports, and stale-session expiry
     * must not end a session whose client still renews its stream URL.
     *
     * @param list<PublicId> $sessionIds
     */
    public function touchSessions(array $sessionIds): void;

    /**
     * The tier a quality named directly at session creation encodes: a ladder tier, or for the source
     * quality the source's own frame. Refuses a tier the source does not fit or the quality policy does
     * not qualify, and the source quality where delivery would not encode it: an unknown frame, a
     * reference tier the policy does not qualify, or a frame the worker's encoder does not take. The
     * ladder's lowest tier serves a source shorter than every tier, as on Auto.
     *
     * @throws RequestedQualityUnavailableException
     */
    public function availableTier(Uuid $videoId, string $quality): QualityTier;

    /** @return array<string, PublicId> The admitted jobs mapped to their session public IDs. */
    public function start(
        Uuid $videoId,
        string $requestId,
        ?int $audioStreamIndex = null,
        int $audioOffsetMs = 0,
        ?string $qualityTier = null,
        ?string $selectedSubtitleKey = null,
        int $subtitleOffsetMs = 0,
        ?string $selectedSubtitleRevision = null,
    ): array;
}
