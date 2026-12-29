<?php

declare(strict_types=1);

namespace App\Catalog\Application\Service\MusicBrainzMatch;

use App\Catalog\Application\Command\MusicBrainzMatch\ApplyMatchCommand;
use App\Catalog\Application\Command\MusicBrainzMatch\MatchApplyOutcome;
use App\Catalog\Application\Command\MusicBrainzMatch\MatchApplyResult;
use App\Catalog\Application\Port\AlbumPortInterface;
use App\Catalog\Application\Port\MatchTagsInterface;
use App\Catalog\Application\Query\MusicBrainzMatch\AlbumSnapshot;
use App\Catalog\Application\QueryHandler\MusicBrainzMatch\MatchSnapshots;
use App\Catalog\Application\QueryHandler\MusicBrainzMatch\MusicBrainzAnswer;
use App\Catalog\Domain\Model\Song;
use App\Catalog\Domain\ValueObject\AlbumMatchReviewReason;
use App\Metadata\Application\DTO\MusicBrainz\MusicBrainzRelease;
use App\Metadata\Application\DTO\MusicBrainz\MusicBrainzReleaseSummary;
use App\Metadata\Application\DTO\MusicBrainz\MusicBrainzSlotWait;
use App\Metadata\Application\Port\MusicBrainzLookupInterface;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Exception\HandlerFailure;
use App\Shared\Application\Exception\ServiceUnavailableException;
use App\Shared\Application\Exception\TransactionDeadlockException;
use App\Shared\Domain\Model\Uuid;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Matches one album without an admin for the album match queue.
 *
 * An unmatched album whose files name a release in their tags is matched with it when all its songs
 * fit that release's tracks, whatever its score.
 *
 * Any other unmatched album runs the search an admin's candidate list runs for the album's own title: a
 * release search on its title and primary artist, repeated once without the comma-separated list
 * in square brackets at the title's end when it has one and finds no release. The hits are ranked
 * by title, artist and track count, and the best five are looked up and scored by their tracks
 * too, all against the title that found them. Editions whose barcode or catalogue number the files
 * name, or whose catalogue number the album's title names, come first and are decided among
 * themselves. MatchConfidence decides; a confident candidate is applied in fill-only automatic mode, which leaves the stored title as it is. A matched album
 * looks up its stored release only and pairs the songs no match has compared yet, the album's
 * other songs holding the tracks they pair with. A song pairs this way only when its length is
 * within the pairing tolerance of the track.
 *
 * Every MusicBrainz call waits for its turn as long as the queue ahead of it needs. Nothing is
 * written when something stands in the way, and the outcome says who waits: a MusicBrainz outage
 * is unavailable, so every album waits; an apply that met changed rows or a deadlock retries this
 * album after a quarter of an hour, and a request MusicBrainz refused retries it after six hours.
 * A cover the Cover Art Archive refuses stands in no one's way: the match is applied without it.
 */
final readonly class AutomaticAlbumMatcher implements AutomaticAlbumMatcherInterface
{
    /** How many release search hits are looked up, as for an admin's candidate list. */
    private const int LOOKUP_LIMIT = 5;

    /** How long an album waits after its apply met changed rows or a deadlock. */
    private const int RETRY_AFTER_CONFLICT_SECONDS = 900;

    /** How long an album waits after MusicBrainz refused a request about it. */
    private const int RETRY_AFTER_REFUSAL_SECONDS = 21_600;

    public function __construct(
        private AlbumPortInterface $albums,
        private MatchSnapshots $snapshots,
        private MusicBrainzLookupInterface $musicBrainz,
        private MatchTagsInterface $tags,
        private AlbumReleaseSearch $releaseSearch,
        private CandidateScorer $scorer,
        private MatchConfidence $confidence,
        private MessageBusInterface $bus,
    ) {
    }

    #[\Override]
    public function match(Uuid $albumId): AutomaticMatchOutcome
    {
        if (!$this->musicBrainz->isEnabled()) {
            return AutomaticMatchOutcome::disabled();
        }
        $album = $this->albums->findFreshByUuid($albumId);
        if ($album === null) {
            return AutomaticMatchOutcome::albumGone();
        }

        $snapshot = $this->snapshots->ofAlbum($album);
        $releaseId = $album->getReleaseMbid();
        try {
            $decision = $releaseId === null
                ? $this->unmatched($snapshot)
                : $this->newSongs($snapshot, $releaseId);
        } catch (ServiceUnavailableException) {
            return AutomaticMatchOutcome::unavailable();
        } catch (ConflictException $refused) {
            return match ($refused->details['reason'] ?? null) {
                MusicBrainzAnswer::DISABLED_REASON => AutomaticMatchOutcome::disabled(),
                MusicBrainzAnswer::REJECTED_REASON => AutomaticMatchOutcome::retryLater(self::RETRY_AFTER_REFUSAL_SECONDS),
                default => throw $refused,
            };
        }

        if (!$decision->isConfident()) {
            return AutomaticMatchOutcome::needsReview(
                $decision->reviewReason ?? AlbumMatchReviewReason::NoCandidates,
                $decision->bestScore,
                count($snapshot->songs),
            );
        }

        return ApplyMatchCommand::automatic($albumId, $decision->match, $releaseId) |> $this->apply(...);
    }

    private function unmatched(AlbumSnapshot $snapshot): MatchDecision
    {
        $tags = $this->tags->ofAlbum($snapshot->album, $snapshot->songs);

        $tagged = $tags->releaseId === null ? null : $this->lookUp($tags->releaseId);

        return ($tagged === null ? null : $this->fitOf($snapshot, $tagged)) ?? $this->search($snapshot, $tags, $tagged);
    }

    /**
     * Searches MusicBrainz for the album's release and decides whether the best one is confident.
     *
     * @param MusicBrainzRelease|null $known a release that needs no second look-up
     */
    private function search(AlbumSnapshot $snapshot, ReleaseTags $tags, ?MusicBrainzRelease $known): MatchDecision
    {
        $found = $this->releaseSearch->find($snapshot->album->getTitle(), $snapshot->primaryArtistName(), MusicBrainzSlotWait::Unbounded);
        $album = $snapshot->localAlbum($found->title);
        $hits = $found->hits;
        $named = $found->namedEditions($tags);
        $ranks = array_map(fn (MusicBrainzReleaseSummary $hit): array => [$named->include($hit->id), $this->scorer->scoreReleaseSummary($hit, $album)], $hits);
        $ranked = array_keys($hits);
        usort($ranked, static fn (int $one, int $other): int => $ranks[$other] <=> $ranks[$one]);

        $releases = array_slice($ranked, 0, self::LOOKUP_LIMIT)
            |> (fn (array $best): array => array_map(fn (int $index): ?MusicBrainzRelease => $hits[$index]->id === $known?->id ? $known : $this->lookUp($hits[$index]->id), $best))
            |> array_filter(...)
            |> (fn (array $releases): array => array_map(fn (MusicBrainzRelease $release): ScoredRelease => $this->scorer->scoreRelease($release, $album), $releases))
            |> array_values(...);
        $amongNamed = $this->confidence->decide(
            array_filter($releases, static fn (ScoredRelease $scored): bool => $named->include($scored->release->id)) |> array_values(...),
            array_filter($releases, static fn (ScoredRelease $scored): bool => $named->leaveOpen($scored->release->id)) |> array_values(...),
        );

        return $amongNamed->isConfident() ? $amongNamed : $this->confidence->decide($releases);
    }

    /** The match with the release the album's files name; null when a song does not fit it. */
    private function fitOf(AlbumSnapshot $snapshot, MusicBrainzRelease $release): ?MatchDecision
    {
        return $this->confidence->fitsNamed($this->scorer->scoreRelease($release, $snapshot->localAlbum()), $snapshot->album->getTitle());
    }

    /**
     * Pairs the songs of a matched album that no match has compared yet against its stored release.
     * TrackPairing pairs all the album's songs with the release together: a song takes the track
     * at its disc and number unless another song is tagged the same, and otherwise the free track
     * its length fits when each is the other's only fit. The first step pairs whatever the
     * lengths, so a new song keeps its pair only within the pairing tolerance, as a confident
     * searched match demands of every pair. A new song outside it is left unpaired: the apply
     * marks it as compared and writes nothing to it. When MusicBrainz no longer has the release,
     * the album is left for review without candidates.
     */
    private function newSongs(AlbumSnapshot $snapshot, string $releaseId): MatchDecision
    {
        $release = $this->lookUp($releaseId);
        if ($release === null) {
            return MatchDecision::needsReview(AlbumMatchReviewReason::NoCandidates, null);
        }

        // A song imported while a match ran was not compared by it, whenever it was created.
        $new = array_filter($snapshot->songs, static fn (Song $song): bool => $song->getMatchCheckedAt() === null)
            |> (static fn (array $songs): array => array_map(static fn (Song $song): string => $song->getId()->toString(), $songs))
            |> array_flip(...);
        $isNew = static fn (LocalTrack $track): bool => isset($new[$track->id]);
        $album = $snapshot->localAlbum();
        $scored = $this->scorer->scoreRelease($release, $album);
        $kept = array_filter($scored->pairs->withinLengthTolerance(), static fn (TrackPair $pair): bool => $isNew($pair->local))
            |> array_values(...);
        $paired = array_map(static fn (TrackPair $pair): string => $pair->local->id, $kept) |> array_flip(...);
        $pairs = new TrackPairs(
            pairs: $kept,
            unpairedLocal: array_filter($album->tracks, static fn (LocalTrack $track): bool => $isNew($track) && !isset($paired[$track->id])) |> array_values(...),
            unpairedRelease: $scored->pairs->unpairedRelease,
        );

        return MatchDecision::confident(new MatchCandidate($release, $scored->score, $pairs, [$release]));
    }

    /** The release with its tracks; null when MusicBrainz no longer has it. */
    private function lookUp(string $releaseId): ?MusicBrainzRelease
    {
        return $this->musicBrainz->fetchRelease($releaseId, MusicBrainzSlotWait::Unbounded) |> MusicBrainzAnswer::unwrap(...);
    }

    /** Applies the candidate and turns the apply's outcome into the queue's. */
    private function apply(ApplyMatchCommand $command): AutomaticMatchOutcome
    {
        try {
            $result = $this->bus->dispatch($command)->last(HandledStamp::class)?->getResult();
        } catch (HandlerFailedException $failed) {
            $cause = HandlerFailure::cause($failed);

            if ($cause instanceof ConflictException && ($cause->details['reason'] ?? null) === MusicBrainzAnswer::DISABLED_REASON) {
                return AutomaticMatchOutcome::disabled();
            }

            // The apply wrote nothing; another writer held the same rows.
            return $cause instanceof TransactionDeadlockException ? AutomaticMatchOutcome::retryLater(self::RETRY_AFTER_CONFLICT_SECONDS) : throw $cause;
        }
        if (!$result instanceof MatchApplyResult) {
            throw new \LogicException('Applying a match returns its result.');
        }

        return match ($result->outcome) {
            // An admin matched the album while MusicBrainz was asked; nothing is left to do.
            MatchApplyOutcome::Applied, MatchApplyOutcome::AlbumMatchedMeanwhile => AutomaticMatchOutcome::matched(),
            MatchApplyOutcome::AlbumGone => AutomaticMatchOutcome::albumGone(),
            MatchApplyOutcome::Stale => AutomaticMatchOutcome::retryLater(self::RETRY_AFTER_CONFLICT_SECONDS),
            MatchApplyOutcome::Unavailable => AutomaticMatchOutcome::unavailable(),
            MatchApplyOutcome::Disabled => AutomaticMatchOutcome::disabled(),
        };
    }
}
