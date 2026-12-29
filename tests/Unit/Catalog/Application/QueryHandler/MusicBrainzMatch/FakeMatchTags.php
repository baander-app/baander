<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Application\QueryHandler\MusicBrainzMatch;

use App\Catalog\Application\Port\MatchTagsInterface;
use App\Catalog\Application\Service\MusicBrainzMatch\ReleaseTags;
use App\Catalog\Domain\Model\Album;
use App\Catalog\Domain\Model\Song;
use DateTimeImmutable;

/** What albums' and songs' files say, as a test sets it; no file is read. */
final class FakeMatchTags implements MatchTagsInterface
{
    /** @var array<string, array{ReleaseTags, DateTimeImmutable}> by album ID, with the time the files were tagged */
    private array $albums = [];

    /** @var array<string, string> the recording ID by song ID */
    private array $songs = [];

    public function tag(Album $album, string $releaseId, DateTimeImmutable $at = new DateTimeImmutable('2026-01-01')): void
    {
        $this->tagWith($album, new ReleaseTags($releaseId), $at);
    }

    public function tagWith(Album $album, ReleaseTags $tags, DateTimeImmutable $at = new DateTimeImmutable('2026-01-01')): void
    {
        $this->albums[$album->getId()->toString()] = [$tags, $at];
    }

    public function tagSong(Song $song, string $recordingId): void
    {
        $this->songs[$song->getId()->toString()] = $recordingId;
    }

    #[\Override]
    public function ofAlbum(Album $album, array $songs, ?DateTimeImmutable $modifiedSince = null): ReleaseTags
    {
        [$tags, $taggedAt] = $this->albums[$album->getId()->toString()] ?? [new ReleaseTags(), null];

        return $songs === [] || $taggedAt < $modifiedSince ? new ReleaseTags() : $tags;
    }

    #[\Override]
    public function recordingIdOf(Song $song): ?string
    {
        return $this->songs[$song->getId()->toString()] ?? null;
    }
}
