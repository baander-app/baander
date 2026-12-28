<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Application\QueryHandler\MusicBrainzMatch;

use App\Catalog\Application\Port\TaggedReleaseInterface;
use App\Catalog\Domain\Model\Album;
use DateTimeImmutable;

/** The release IDs that albums' files name, as a test sets them; no file is read. */
final class FakeTaggedReleases implements TaggedReleaseInterface
{
    /** @var array<string, array{string, DateTimeImmutable}> by album ID, with the time the files were tagged */
    private array $tags = [];

    public function tag(Album $album, string $releaseId, DateTimeImmutable $at = new DateTimeImmutable('2026-01-01')): void
    {
        $this->tags[$album->getId()->toString()] = [$releaseId, $at];
    }

    #[\Override]
    public function releaseIdOf(Album $album, array $songs, ?DateTimeImmutable $modifiedSince = null): ?string
    {
        [$releaseId, $taggedAt] = $this->tags[$album->getId()->toString()] ?? [null, null];

        return $songs === [] || $taggedAt < $modifiedSince ? null : $releaseId;
    }
}
