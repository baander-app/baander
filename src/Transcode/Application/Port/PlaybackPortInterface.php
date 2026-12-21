<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port;

use App\Party\Application\DTO\PartyPlaybackGrant;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\Model\PublicId;
use App\Transcode\Application\DTO\PlaybackEndReason;
use App\Transcode\Application\Exception\RequestedQualityUnavailableException;
use App\Transcode\Domain\ValueObject\QualityTier;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

interface PlaybackPortInterface extends PlaybackAccessInterface
{
    /** Age after which a reflecting sign touches the session's sign of life; a loaded native client renews at this cadence. */
    public const int REFRESH_SIGN_OF_LIFE_SECONDS = 30;

    /**
     * As the contract's check, and for a request that names a party, the party's playback grant
     * admits the video once the user's own libraries refuse it.
     *
     * @throws AccessDeniedException when neither admits the video
     */
    public function assertAccess(Uuid $videoId, ?PublicId $party = null): void;

    /**
     * The party's playback grant for the authenticated user's playback of the video. A start that
     * names a party needs it whatever the user's own libraries hold: the start takes one of the
     * party's transcode slots and carries the party on its sessions.
     *
     * @throws AccessDeniedException when the user is no live, unbarred member of the active party or
     *                               the video is neither its current item nor waiting in its queue
     */
    public function partyGrant(Uuid $videoId, PublicId $party): PartyPlaybackGrant;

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
     * must not end a session whose client still renews its stream URL. A
     * refreshing sign renews a session aged by `$minimumAgeSeconds`; the default
     * leaves ordinary signs beside live playback reports alone for an hour.
     *
     * @param list<PublicId> $sessionIds
     */
    public function touchSessions(array $sessionIds, int $minimumAgeSeconds = 3600): void;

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

    /**
     * Admits the video's sessions at the given starting cursor and play status, both for a new
     * session and as the desired state of a session this client already holds.
     *
     * @return array<string, PublicId> The admitted jobs mapped to their session public IDs.
     */
    public function start(
        Uuid $videoId,
        string $requestId,
        ?int $audioStreamIndex = null,
        int $audioOffsetMs = 0,
        ?string $qualityTier = null,
        ?string $selectedSubtitleKey = null,
        int $subtitleOffsetMs = 0,
        ?string $selectedSubtitleRevision = null,
        ?PublicId $party = null,
        float $position = 0.0,
        string $status = 'running',
    ): array;
}
