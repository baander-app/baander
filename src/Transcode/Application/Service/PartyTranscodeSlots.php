<?php

declare(strict_types=1);

namespace App\Transcode\Application\Service;

use App\Party\Application\DTO\PartyPlaybackCoverage;
use App\Party\Application\DTO\PartyPlaybackGrant;
use App\Party\Application\Port\PartyPlaybackGrantPortInterface;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Transcode\Application\DTO\PartyTranscodePlayback;
use App\Transcode\Application\Port\PartyPlaybackEndPortInterface;
use App\Transcode\Application\Port\PartyTranscodeSessionPort;
use App\Transcode\Application\Port\PartyTranscodeSlotUsagePortInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * A party's transcode slots. A slot is one member playback, a user and request ID, with live transcode
 * sessions started for an item the party's grant still covers: its current item or one waiting in its
 * queue, played by a live, unbarred member. The automatic quality tiers of one start share a slot, and
 * a stream copy takes one as an encode does; members never share an encode.
 *
 * Lock order: the user's advisory lock, then the party's advisory lock and FOR KEY SHARE on its row,
 * then the transcode share's row locks. Ending a playback takes no party lock.
 */
final readonly class PartyTranscodeSlots implements PartyPlaybackEndPortInterface, PartyTranscodeSlotUsagePortInterface
{
    public function __construct(
        private PartyTranscodeSessionPort $store,
        private PartyPlaybackGrantPortInterface $parties,
        private TranscodePlaybackControl $playback,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Admits one start of the member's playback under the party's grant, inside the start's
     * transaction right after the user's lock. A playback the party already counts always passes, so
     * the later tiers of an admitted start do.
     *
     * @throws AccessDeniedException when the grant ended after the start was authorized
     * @throws ConflictException carrying the party refusal code when every slot is taken
     */
    public function admit(Uuid $userId, string $requestId, PartyPlaybackGrant $grant): void
    {
        $this->store->lockParty($grant->partyId);
        $coverage = $this->parties->coverage($grant->partyId);
        if (!$coverage->covers($userId, $grant->itemId)) {
            throw new AccessDeniedException('Video is not accessible.');
        }
        $counted = $this->holding($grant->partyId, $coverage);
        if (!in_array($userId->toString() . ' ' . $requestId, $counted, true)) {
            $this->parties->assertSlotFree(count($counted));
        }
    }

    public function slotsInUse(Uuid $partyId): int
    {
        return $this->holding($partyId, $this->parties->coverage($partyId)) |> count(...);
    }

    /** Records the party on the session the start admitted and its job, in the start's transaction. */
    public function record(Uuid $sessionId, Uuid $jobId, PartyPlaybackGrant $grant): void
    {
        $this->store->record($sessionId, $jobId, $grant);
    }

    /**
     * The grant a job's last party start recorded, while it still covers the owner and the job's
     * video; null outside a party.
     */
    public function jobGrant(Uuid $jobId, Uuid $ownerId, Uuid $videoId): ?PartyPlaybackGrant
    {
        $tag = $this->store->jobParty($jobId);
        $grant = $tag === null ? null : $this->parties->regrant($ownerId, $tag[0], $tag[1]);

        return $grant !== null && $grant->mediaId->equals($videoId) ? $grant : null;
    }

    /**
     * The libraries the job's party grant opens for reads about its video, such as its subtitles,
     * once the owner's own show nothing; null outside a party or once the grant ended.
     */
    public function jobScope(Uuid $jobId, Uuid $ownerId, Uuid $videoId): ?LibraryReadScope
    {
        $grant = $this->jobGrant($jobId, $ownerId, $videoId);

        return $grant === null ? null : $this->parties->videoScope($grant);
    }

    public function endUngranted(Uuid $partyId): void
    {
        $coverage = $this->parties->coverage($partyId);
        $ended = [];
        foreach ($this->store->playbacks($partyId) as $playback) {
            if (isset($ended[$playback->playback()]) || ($playback->itemId !== null && $coverage->covers($playback->userId, $playback->itemId))) {
                continue;
            }
            // The cancel a player sends: it ends every quality tier of the playback.
            try {
                $this->playback->apply($playback->sessionId, Uuid::generate()->toString(), status: 'cancelled', missingIsNoop: true);
                $ended[$playback->playback()] = true;
            } catch (\Throwable $failure) {
                // The party's change has committed; the grant check on every segment request still
                // refuses this playback, and the next change of the party ends it again.
                $this->logger->warning('A party playback the grant no longer covers did not end.', ['session' => $playback->sessionId->toString(), 'exception' => $failure]);
            }
        }
    }

    public function endUngrantedOf(Uuid $userId): void
    {
        foreach ($this->store->partiesOf($userId) as $partyId) {
            // endUngranted() reads the party's coverage and playbacks outside its per-playback
            // try; a party whose reads fail must not leave the user's playbacks in the parties
            // after it running.
            try {
                $this->endUngranted($partyId);
            } catch (\Throwable $failure) {
                $this->logger->warning('The party playbacks of a departed user did not end in one party.', [
                    'party' => $partyId->toString(),
                    'user' => $userId->toString(),
                    'exception' => $failure,
                ]);
            }
        }
    }

    /**
     * The member playbacks that hold one of the party's slots: those with a live session for an
     * item the coverage still grants its member.
     *
     * @return list<string> each playback once, as PartyTranscodePlayback::playback() names it
     */
    private function holding(Uuid $partyId, PartyPlaybackCoverage $coverage): array
    {
        return $this->store->playbacks($partyId)
            |> (static fn (array $playbacks): array => array_filter($playbacks, static fn (PartyTranscodePlayback $playback): bool => $playback->itemId !== null && $coverage->covers($playback->userId, $playback->itemId)))
            |> (static fn (array $playbacks): array => array_map(static fn (PartyTranscodePlayback $playback): string => $playback->playback(), $playbacks))
            |> array_unique(...)
            |> array_values(...);
    }
}
