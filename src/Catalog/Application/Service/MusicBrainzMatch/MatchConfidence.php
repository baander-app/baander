<?php

declare(strict_types=1);

namespace App\Catalog\Application\Service\MusicBrainzMatch;

use App\Catalog\Domain\ValueObject\AlbumMatchReviewReason;
use App\Metadata\Application\DTO\MusicBrainz\MusicBrainzCreditedArtist;
use App\Metadata\Application\DTO\MusicBrainz\MusicBrainzRelease;
use App\Metadata\Application\DTO\MusicBrainz\MusicBrainzTrack;

/**
 * Decides whether the best of an album's scored releases may be applied without an admin.
 *
 * The best release first takes in its twins: editions scoring less than the lead below it that hold
 * the same tracks in the same order with the same titles and artist credits, apart from case and
 * punctuation such as the kind of apostrophe, and lengths within the pairing tolerance of each
 * other, whatever their recording IDs and however their discs split the tracks. The candidate is confident when
 * it has the album's track count, pairs every local track within the tolerance, scores at least
 * 90 and leads the best remaining release by at least 10. Otherwise the album needs review for the
 * first of those checks that fails; an album without releases needs review for having none.
 */
final class MatchConfidence
{
    public const int MINIMUM_SCORE = 90;
    public const int MINIMUM_LEAD = 10;

    /**
     * @param list<ScoredRelease> $releases the album's looked-up releases, in any order
     * @param list<ScoredRelease> $possible releases that only count when they are twins of the best one: the
     *                                      candidate stands for them too, but never records one of them
     */
    public function decide(array $releases, array $possible = []): MatchDecision
    {
        usort($releases, self::better(...));
        $best = array_first($releases);
        if ($best === null) {
            return MatchDecision::needsReview(AlbumMatchReviewReason::NoCandidates, null);
        }

        $isTwin = static fn (ScoredRelease $scored): bool => $scored === $best
            || ($best->score - $scored->score < self::MINIMUM_LEAD && self::areTwins($best->release, $scored->release));
        $candidate = self::collapse(
            array_filter($releases, $isTwin) |> array_values(...),
            array_filter($possible, $isTwin) |> array_values(...),
        );
        $runnerUp = array_find($releases, static fn (ScoredRelease $scored): bool => !$isTwin($scored));
        $reason = self::reviewReason($candidate, $runnerUp);

        return $reason === null
            ? MatchDecision::confident($candidate)
            : MatchDecision::needsReview($reason, $candidate->score);
    }

    /**
     * The match with a release that the album's files name; null when a song pairs with no track of it
     * within the tolerance. The score, the lead and the track count guard against a wrong guess, and
     * nothing was guessed here. An album may therefore lack tracks of the release, but then its title
     * has to resemble the release's: the songs may be a selection their owner made.
     */
    public function fitsNamed(ScoredRelease $named, string $albumTitle): ?MatchDecision
    {
        $pairs = $named->pairs;
        $fits = $pairs->pairs !== []
            && self::pairsEverySong($pairs)
            && ($pairs->unpairedRelease === [] || CandidateScorer::titlesResemble(ReleaseSearchTitle::shortened($albumTitle), $named->release->title));

        return $fits ? MatchDecision::confident(new MatchCandidate($named->release, $named->score, $pairs, [$named->release])) : null;
    }

    private static function pairsEverySong(TrackPairs $pairs): bool
    {
        return $pairs->unpairedLocal === []
            && array_all($pairs->pairs, static fn (TrackPair $pair): bool => $pair->isWithinLengthTolerance());
    }

    private static function reviewReason(MatchCandidate $candidate, ?ScoredRelease $runnerUp): ?AlbumMatchReviewReason
    {
        $pairs = $candidate->pairs;

        return match (true) {
            $candidate->release->trackCount() !== count($pairs->pairs) + count($pairs->unpairedLocal) => AlbumMatchReviewReason::TrackCountDiffers,
            !self::pairsEverySong($pairs) => AlbumMatchReviewReason::TrackLengthsDiffer,
            $candidate->score < self::MINIMUM_SCORE => AlbumMatchReviewReason::LowScore,
            $runnerUp !== null && $candidate->score - $runnerUp->score < self::MINIMUM_LEAD => AlbumMatchReviewReason::CloseRunnerUp,
            default => null,
        };
    }

    /**
     * One candidate for the best release and its twins. Twins may split the same tracks into discs
     * differently, and a match writes the disc and number of the track each song is paired with, so
     * the candidate stands for the twin that keeps the most songs at their own disc and number, the
     * earliest released of those, and pairs the songs as that twin does.
     *
     * @param non-empty-list<ScoredRelease> $twins
     * @param list<ScoredRelease>           $possible twins that the candidate does not record
     */
    private static function collapse(array $twins, array $possible): MatchCandidate
    {
        $earlier = static fn (ScoredRelease $one, ScoredRelease $other): int => self::earlier($one->release, $other->release);
        usort($twins, $earlier);
        $editions = [...$twins, ...$possible];
        usort($editions, $earlier);
        $mostInPlace = array_map(self::songsInPlace(...), $twins) |> max(...);
        $recorded = array_find($twins, static fn (ScoredRelease $twin): bool => self::songsInPlace($twin) === $mostInPlace) ?? $twins[0];

        return new MatchCandidate(
            release: $recorded->release,
            score: array_column($twins, 'score') |> max(...),
            pairs: $recorded->pairs,
            editions: array_column($editions, 'release'),
        );
    }

    /** How many songs the release pairs with the track at their own disc and number; a song without a disc counts as on the first. */
    private static function songsInPlace(ScoredRelease $scored): int
    {
        return array_filter(
            $scored->pairs->pairs,
            static fn (TrackPair $pair): bool => ($pair->local->disc ?? 1) === $pair->release->disc && $pair->local->position === $pair->release->track->position,
        ) |> count(...);
    }

    private static function areTwins(MusicBrainzRelease $one, MusicBrainzRelease $other): bool
    {
        $otherTracks = $other->tracks();

        return count($one->tracks()) === count($otherTracks)
            && array_all($one->tracks(), static fn (MusicBrainzTrack $track, int $index): bool => self::twinTracks($track, $otherTracks[$index]));
    }

    private static function twinTracks(MusicBrainzTrack $one, MusicBrainzTrack $other): bool
    {
        return CandidateScorer::namesAgree($one->title, $other->title)
            && self::creditsAgree($one->artistCredit->artists, $other->artistCredit->artists)
            && self::lengthsAgree($one->lengthMs, $other->lengthMs);
    }

    /**
     * @param list<MusicBrainzCreditedArtist> $one
     * @param list<MusicBrainzCreditedArtist> $other
     */
    private static function creditsAgree(array $one, array $other): bool
    {
        return count($one) === count($other)
            && array_all($one, static fn (MusicBrainzCreditedArtist $artist, int $index): bool => $artist->artistId === $other[$index]->artistId
                && CandidateScorer::namesAgree($artist->name, $other[$index]->name)
                && CandidateScorer::namesAgree($artist->joinPhrase, $other[$index]->joinPhrase));
    }

    private static function lengthsAgree(?int $oneMs, ?int $otherMs): bool
    {
        if ($oneMs === null || $otherMs === null) {
            return $oneMs === $otherMs;
        }

        return abs($oneMs - $otherMs) <= TrackPairing::LENGTH_TOLERANCE_SECONDS * 1000;
    }

    /** Higher score first, then the earlier release. */
    private static function better(ScoredRelease $one, ScoredRelease $other): int
    {
        return $other->score <=> $one->score ?: self::earlier($one->release, $other->release);
    }

    /**
     * Earlier release date first, a partial date counting as the start of the period it names and
     * an unknown date last, then lower release ID.
     */
    private static function earlier(MusicBrainzRelease $one, MusicBrainzRelease $other): int
    {
        return [$one->date === null, $one->date, $one->id] <=> [$other->date === null, $other->date, $other->id];
    }
}
