<?php

declare(strict_types=1);

namespace App\Catalog\Application\Service;

use App\Activity\Application\DTO\MemberPlays;
use App\Activity\Application\DTO\SavedPlayQueue;
use App\Catalog\Application\Dto\SubsonicAlbum;
use App\Catalog\Application\Dto\SubsonicArtist;
use App\Catalog\Application\Dto\SubsonicMember;
use App\Catalog\Application\Dto\SubsonicSong;
use App\Playlist\Application\DTO\MemberPlaylist;
use DateTimeImmutable;

/**
 * Writes catalog items as the entries of the Subsonic protocol and its OpenSubsonic additions. The
 * protocol has two shapes for an album and an artist: the older one by folder, where an album is a
 * directory entry like a song, and the newer one by tag.
 *
 * A field without a value is left out.
 *
 * @phpstan-import-type Credit from SubsonicSong
 */
final class SubsonicEntryMapper
{
    /** @return array<string, mixed> a `Child` */
    public static function song(SubsonicSong $song, ?DateTimeImmutable $starred, ?int $rating, ?MemberPlays $plays): array
    {
        $artists = $song->artists === [] ? $song->albumArtists : $song->artists;
        $extension = pathinfo($song->path, PATHINFO_EXTENSION);

        return self::withValues([
            'id' => $song->publicId,
            'parent' => $song->albumPublicId,
            'isDir' => false,
            'title' => $song->title,
            'album' => $song->albumTitle,
            'artist' => self::names($artists),
            'track' => $song->track,
            'year' => $song->year,
            'genre' => $song->genres[0] ?? null,
            'coverArt' => $song->albumHasCover ? $song->albumPublicId : null,
            'size' => $song->size,
            'contentType' => $song->mimeType,
            'suffix' => $extension === '' ? null : mb_strtolower($extension),
            'duration' => (int) round($song->length),
            'bitRate' => $song->bitrate === null ? null : (int) round($song->bitrate / 1000),
            'samplingRate' => $song->sampleRate,
            'channelCount' => $song->channels,
            'isVideo' => false,
            'discNumber' => $song->disc,
            'created' => self::time($song->createdAt),
            'albumId' => $song->albumPublicId,
            'artistId' => $artists[0]['id'] ?? null,
            'type' => 'music',
            ...self::marks($starred, $rating, $plays),
            'genres' => self::genres($song->genres),
            'artists' => $artists,
            'displayArtist' => self::names($artists),
            'albumArtists' => $song->albumArtists,
            'displayAlbumArtist' => self::names($song->albumArtists),
        ]);
    }

    /** @return array<string, mixed> an `AlbumID3` */
    public static function album(SubsonicAlbum $album, ?DateTimeImmutable $starred, ?int $rating, ?MemberPlays $plays): array
    {
        return self::withValues([
            'id' => $album->publicId,
            'name' => $album->title,
            'artist' => self::names($album->artists),
            'artistId' => $album->artists[0]['id'] ?? null,
            'coverArt' => $album->hasCover ? $album->publicId : null,
            'songCount' => $album->songCount,
            'duration' => (int) round($album->length),
            'created' => self::time($album->createdAt),
            'year' => $album->year,
            'genre' => $album->genres[0] ?? null,
            ...self::marks($starred, $rating, $plays),
            'genres' => self::genres($album->genres),
            'artists' => $album->artists,
            'displayArtist' => self::names($album->artists),
        ]);
    }

    /** @return array<string, mixed> a `Child` that is a directory */
    public static function albumDirectory(SubsonicAlbum $album, ?DateTimeImmutable $starred, ?int $rating, ?MemberPlays $plays): array
    {
        return self::withValues([
            'id' => $album->publicId,
            'parent' => $album->artists[0]['id'] ?? null,
            'isDir' => true,
            'title' => $album->title,
            'album' => $album->title,
            'artist' => self::names($album->artists),
            'year' => $album->year,
            'genre' => $album->genres[0] ?? null,
            'coverArt' => $album->hasCover ? $album->publicId : null,
            'duration' => (int) round($album->length),
            'created' => self::time($album->createdAt),
            'artistId' => $album->artists[0]['id'] ?? null,
            ...self::marks($starred, $rating, $plays),
        ]);
    }

    /** @return array<string, mixed> an `ArtistID3` */
    public static function artist(SubsonicArtist $artist, ?DateTimeImmutable $starred, ?int $rating): array
    {
        return self::withValues([
            'id' => $artist->publicId,
            'name' => $artist->name,
            'coverArt' => $artist->hasCover ? $artist->publicId : null,
            'albumCount' => $artist->albumCount,
            'starred' => self::time($starred),
            'userRating' => $rating,
        ]);
    }

    /** @return array<string, mixed> an `Artist` */
    public static function artistDirectory(SubsonicArtist $artist, ?DateTimeImmutable $starred, ?int $rating): array
    {
        return self::withValues([
            'id' => $artist->publicId,
            'name' => $artist->name,
            'starred' => self::time($starred),
            'userRating' => $rating,
        ]);
    }

    /** @return array<string, mixed> a `Playlist` without its songs */
    public static function playlist(MemberPlaylist $playlist, SubsonicMember $member): array
    {
        return self::withValues([
            'id' => $playlist->publicId->toString(),
            'name' => $playlist->name,
            'comment' => $playlist->description,
            // Nobody's email address but the member's own is shown to them.
            'owner' => $playlist->isOwn ? $member->username : $playlist->ownerName,
            'public' => $playlist->isPublic,
            'readonly' => !$playlist->mayChangeSongs,
            'songCount' => $playlist->songCount,
            'duration' => (int) round($playlist->length),
            'created' => self::time($playlist->createdAt),
            'changed' => self::time($playlist->updatedAt),
        ]);
    }

    /** @return array<string, mixed> a `PlayQueue` without its songs, also of a member who has saved none */
    public static function playQueue(?SavedPlayQueue $queue, SubsonicMember $member): array
    {
        return [
            'position' => $queue->position ?? 0,
            'username' => $member->username,
            'changed' => self::time($queue->savedAt ?? new DateTimeImmutable('@0')),
            'changedBy' => $queue->client ?? '',
        ];
    }

    /** @return array<string, mixed> */
    private static function marks(?DateTimeImmutable $starred, ?int $rating, ?MemberPlays $plays): array
    {
        return [
            'playCount' => $plays->count ?? 0,
            'played' => self::time($plays?->lastPlayedAt),
            'starred' => self::time($starred),
            'userRating' => $rating,
        ];
    }

    /** @param list<Credit> $credits */
    private static function names(array $credits): string
    {
        return implode(', ', array_column($credits, 'name'));
    }

    /**
     * @param list<string> $genres
     *
     * @return list<array{name: string}>
     */
    private static function genres(array $genres): array
    {
        return array_map(static fn (string $genre): array => ['name' => $genre], $genres);
    }

    private static function time(?DateTimeImmutable $time): ?string
    {
        return $time?->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }

    /**
     * @param array<string, mixed> $entry
     *
     * @return array<string, mixed>
     */
    private static function withValues(array $entry): array
    {
        return array_filter($entry, static fn (mixed $value): bool => $value !== null);
    }
}
