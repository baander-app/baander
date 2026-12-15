<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port;

use App\Party\Application\DTO\PartyPlaybackGrant;
use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\DTO\PartyTranscodePlayback;

/** The party a transcode playback was started for, as its sessions and job record it. */
interface PartyTranscodeSessionPort
{
    /**
     * Serializes the party's transcode starts until the transaction ends. A start takes it after the
     * user's lock and before any transcode row lock.
     */
    public function lockParty(Uuid $partyId): void;

    /** Records on the session and its job the party and item the playback was started for. */
    public function record(Uuid $sessionId, Uuid $jobId, PartyPlaybackGrant $grant): void;

    /**
     * The party's live transcode sessions, in session id order.
     *
     * @return list<PartyTranscodePlayback>
     */
    public function playbacks(Uuid $partyId): array;

    /**
     * The parties the user's live transcode sessions were started for, each once, in party id order.
     *
     * @return list<Uuid>
     */
    public function partiesOf(Uuid $userId): array;

    /**
     * The party and item the job's last party start recorded; null for a job started outside a party
     * or whose party or item was deleted.
     *
     * @return ?array{Uuid, Uuid} the party id and the item id
     */
    public function jobParty(Uuid $jobId): ?array;
}
