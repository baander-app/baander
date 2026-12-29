<?php

declare(strict_types=1);

namespace App\Catalog\Application\QueryHandler\MusicBrainzMatch;

use App\Catalog\Application\Port\MatchTagsInterface;
use App\Catalog\Application\Query\MusicBrainzMatch\AlbumSnapshot;
use App\Catalog\Application\Query\MusicBrainzMatch\ArtistCandidate;
use App\Catalog\Application\Query\MusicBrainzMatch\MatchCandidates;
use App\Catalog\Application\Query\MusicBrainzMatch\MatchEvidence;
use App\Catalog\Application\Query\MusicBrainzMatch\MatchItemType;
use App\Catalog\Application\Query\MusicBrainzMatch\RecordingCandidate;
use App\Catalog\Application\Query\MusicBrainzMatch\ReleaseCandidate;
use App\Catalog\Application\Query\MusicBrainzMatch\SearchMatchCandidatesQuery;
use App\Catalog\Application\Service\MusicBrainzMatch\AlbumReleaseSearch;
use App\Catalog\Application\Service\MusicBrainzMatch\CandidateScorer;
use App\Catalog\Application\Service\MusicBrainzMatch\LocalAlbum;
use App\Catalog\Application\Service\MusicBrainzMatch\LocalArtist;
use App\Catalog\Application\Service\MusicBrainzMatch\LocalSong;
use App\Catalog\Application\Service\MusicBrainzMatch\ReleaseSearchHits;
use App\Catalog\Application\Service\MusicBrainzMatch\ReleaseTags;
use App\Metadata\Application\DTO\MusicBrainz\MusicBrainzArtist;
use App\Metadata\Application\DTO\MusicBrainz\MusicBrainzRecording;
use App\Metadata\Application\DTO\MusicBrainz\MusicBrainzRelease;
use App\Metadata\Application\DTO\MusicBrainz\MusicBrainzReleaseSummary;
use App\Metadata\Application\Port\MusicBrainzLookupInterface;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Exception\ServiceUnavailableException;
use Closure;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Handles SearchMatchCandidatesQuery: the item is read first, so an unknown item never spends a
 * MusicBrainz request. Candidates are scored by their fit to the item, compared with the title and
 * artist searched: the admin's edited ones when given, the item's own otherwise.
 *
 * - An album runs a release search on its title and primary artist (the title alone when it has
 *   none), ranks the hits by title, artist and track count, looks up the best five and scores them
 *   by their tracks too. A title the admin typed is searched as typed, once. The album's own title
 *   is searched once more without the comma-separated list in square brackets at its end when it
 *   has one and finds no release; the candidates are then scored against that shortened title,
 *   which the answer names as the title searched. Unless the admin typed a title or an artist, the
 *   release that the album's files name in their tags comes first, whatever its score, as one of the
 *   five. An edition whose barcode or catalogue number the files name, or whose catalogue number the
 *   album's title names, is always looked up and comes before others that score alike.
 * - A song runs one recording search on its title and the artist text it shows. Unless the admin typed
 *   a title or an artist, the recording that its file names comes first, whatever its score.
 * - An artist runs one artist search on its name.
 *
 * Every list holds at most five candidates, best first; candidates that score alike keep
 * MusicBrainz's order. A hit whose lookup finds nothing is left out; any MusicBrainz outage fails the
 * whole search rather than shortening the list.
 */
#[AsMessageHandler]
final readonly class SearchMatchCandidatesHandler
{
    /** How many candidates a search lists, and how many release hits an album search looks up. */
    public const int CANDIDATE_LIMIT = 5;

    public function __construct(
        private MusicBrainzLookupInterface $musicBrainz,
        private CandidateScorer $scorer,
        private MatchSnapshots $snapshots,
        private MatchTagsInterface $tags,
        private AlbumReleaseSearch $releaseSearch,
    ) {
    }

    /**
     * @throws InvalidInputException       when the public ID is malformed
     * @throws NotFoundException           when no such item exists
     * @throws ServiceUnavailableException when MusicBrainz did not answer the search or a lookup (`musicbrainz_unavailable`)
     * @throws ConflictException           when MusicBrainz rejected a request (`musicbrainz_rejected`)
     */
    public function __invoke(SearchMatchCandidatesQuery $query): MatchCandidates
    {
        return match ($query->type) {
            MatchItemType::Album => $this->albumCandidates($query),
            MatchItemType::Song => $this->songCandidates($query),
            MatchItemType::Artist => $this->artistCandidates($query),
        };
    }

    private function albumCandidates(SearchMatchCandidatesQuery $query): MatchCandidates
    {
        $snapshot = $this->snapshots->album($query->publicId);
        $artist = self::searchedArtist($query->artist, $snapshot->primaryArtistName());
        $found = $this->releaseHits(self::edited($query->title), $snapshot->album->getTitle(), $artist);
        $album = $snapshot->localAlbum($found->title, self::edited($query->artist));

        $tags = self::isTyped($query) ? new ReleaseTags() : $this->tags->ofAlbum($snapshot->album, $snapshot->songs);
        $tagged = $tags->releaseId === null ? null : $this->lookUpRelease($tags->releaseId);
        $others = array_filter($found->hits, static fn (MusicBrainzReleaseSummary $hit): bool => $hit->id !== $tagged?->id) |> array_values(...);
        $named = $found->namedEditions($tags);

        $candidates = self::best(
            $others,
            fn (MusicBrainzReleaseSummary $hit): array => [$named->include($hit->id), $this->scorer->scoreReleaseSummary($hit, $album)],
            $tagged === null ? self::CANDIDATE_LIMIT : self::CANDIDATE_LIMIT - 1,
        )
            |> (fn (array $best): array => array_map(fn (MusicBrainzReleaseSummary $hit): ?MusicBrainzRelease => $this->lookUpRelease($hit->id), $best))
            |> array_filter(...)
            |> (fn (array $releases): array => array_map(fn (MusicBrainzRelease $release): ReleaseCandidate => $this->releaseCandidate($release, $album, $named->evidenceOf($release->id)), $releases))
            |> array_values(...)
            |> (static fn (array $scored): array => self::best($scored, static fn (ReleaseCandidate $candidate): int => $candidate->score));
        $first = $tagged === null ? [] : [$this->releaseCandidate($tagged, $album, MatchEvidence::FileId)];

        return new MatchCandidates(MatchItemType::Album, $query->publicId, $found->title, $artist, [...$first, ...$candidates]);
    }

    /**
     * The release hits for a title the admin typed, searched as typed and once, or else for the
     * album's own title, which is searched again in its shortened form when it finds no release.
     */
    private function releaseHits(?string $typed, string $own, ?string $artist): ReleaseSearchHits
    {
        return $typed === null
            ? $this->releaseSearch->find($own, $artist)
            : new ReleaseSearchHits($typed, $this->musicBrainz->findReleases($typed, $artist) |> MusicBrainzAnswer::unwrap(...));
    }

    private function songCandidates(SearchMatchCandidatesQuery $query): MatchCandidates
    {
        $snapshot = $this->snapshots->song($query->publicId);
        $title = self::edited($query->title) ?? $snapshot->song->getTitle();
        $artist = self::searchedArtist($query->artist, $snapshot->primaryArtistName());
        $song = $snapshot->localSong($title, self::edited($query->artist));

        $hits = $this->musicBrainz->findRecordings($title, $artist) |> MusicBrainzAnswer::unwrap(...);
        $taggedId = self::isTyped($query) ? null : $this->tags->recordingIdOf($snapshot->song);
        $tagged = $taggedId === null ? null : array_find($hits, static fn (MusicBrainzRecording $hit): bool => $hit->id === $taggedId)
            ?? ($this->musicBrainz->fetchRecording($taggedId) |> MusicBrainzAnswer::unwrap(...));

        $candidates = array_filter($hits, static fn (MusicBrainzRecording $hit): bool => $hit->id !== $tagged?->id)
            |> array_values(...)
            |> (fn (array $others): array => array_map(fn (MusicBrainzRecording $hit): RecordingCandidate => $this->recordingCandidate($hit, $song), $others))
            |> (static fn (array $scored): array => self::best(
                $scored,
                static fn (RecordingCandidate $candidate): int => $candidate->score,
                $tagged === null ? self::CANDIDATE_LIMIT : self::CANDIDATE_LIMIT - 1,
            ));
        $first = $tagged === null ? [] : [$this->recordingCandidate($tagged, $song, MatchEvidence::FileId)];

        return new MatchCandidates(MatchItemType::Song, $query->publicId, $title, $artist, [...$first, ...$candidates]);
    }

    private function artistCandidates(SearchMatchCandidatesQuery $query): MatchCandidates
    {
        $stored = $this->snapshots->artist($query->publicId);
        $name = self::edited($query->title) ?? $stored->getName();
        $artist = new LocalArtist($name, $stored->getDisambiguation());

        $candidates = $this->musicBrainz->findArtists($name)
            |> MusicBrainzAnswer::unwrap(...)
            |> (fn (array $hits): array => array_map(fn (MusicBrainzArtist $hit): ArtistCandidate => ArtistCandidate::of($hit, $this->scorer->scoreArtist($hit, $artist)), $hits))
            |> (static fn (array $scored): array => self::best($scored, static fn (ArtistCandidate $candidate): int => $candidate->score));

        return new MatchCandidates(MatchItemType::Artist, $query->publicId, $name, null, $candidates);
    }

    /** The release with its tracks; null when MusicBrainz no longer has it. */
    private function lookUpRelease(string $releaseId): ?MusicBrainzRelease
    {
        return $this->musicBrainz->fetchRelease($releaseId) |> MusicBrainzAnswer::unwrap(...);
    }

    /** Whether the admin typed what to search for, which then counts instead of what the files say. */
    private static function isTyped(SearchMatchCandidatesQuery $query): bool
    {
        return self::edited($query->title) !== null || $query->artist !== null;
    }

    private function releaseCandidate(MusicBrainzRelease $release, LocalAlbum $album, ?MatchEvidence $namedBy): ReleaseCandidate
    {
        return ReleaseCandidate::of($release, $this->scorer->scoreRelease($release, $album)->score, $namedBy);
    }

    private function recordingCandidate(MusicBrainzRecording $recording, LocalSong $song, ?MatchEvidence $namedBy = null): RecordingCandidate
    {
        return RecordingCandidate::of($recording, $this->scorer->scoreRecording($recording, $song), $namedBy);
    }

    /**
     * The best-scoring items, at most $limit, best first; equal scores keep their order.
     *
     * @template T
     *
     * @param list<T>                          $items
     * @param Closure(T): (int|array{bool, int}) $score pairs compare by their first value, then by their second
     *
     * @return list<T>
     */
    private static function best(array $items, Closure $score, int $limit = self::CANDIDATE_LIMIT): array
    {
        $scores = array_map($score, $items);
        $order = array_keys($items);
        usort($order, static fn (int $one, int $other): int => $scores[$other] <=> $scores[$one]);

        return array_slice($order, 0, $limit)
            |> (static fn (array $indexes): array => array_map(static fn (int $index): mixed => $items[$index], $indexes));
    }

    /**
     * The artist to search: the item's own when the admin left the artist alone, none when the
     * admin blanked it, else the admin's edit. The fit score compares candidates with the edit, or
     * with the item's own artist when there is none.
     *
     * @param string|null $own the item's primary artist
     */
    private static function searchedArtist(?string $edit, ?string $own): ?string
    {
        return $edit === null ? $own : self::edited($edit);
    }

    /** The admin's edit, trimmed; null when there is none or it is blank. */
    private static function edited(?string $value): ?string
    {
        $value = trim($value ?? '');

        return $value === '' ? null : $value;
    }
}
