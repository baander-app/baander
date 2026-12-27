<?php

declare(strict_types=1);

namespace App\Media\Infrastructure\Service;

use App\Catalog\Domain\Model\Song;
use App\Catalog\Domain\Repository\SongRepositoryInterface;
use App\Library\Application\Port\LibraryMediaFileRefusedException;
use App\Library\Application\Port\LibraryMediaFileResolverInterface;
use App\Media\Application\Port\StreamPortInterface;
use App\Media\Domain\Model\TrackStreamMetadata;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\MediaContainer;
use App\Shared\Domain\ValueObject\MediaKind;

final class StreamService implements StreamPortInterface
{
    public function __construct(
        private readonly SongRepositoryInterface $songRepository,
        private readonly LibraryMediaFileResolverInterface $mediaFiles,
    ) {
    }

    public function resolveTrackPath(PublicId $trackId): string
    {
        $song = $this->findSong($trackId);
        $libraryId = $this->songRepository->getLibraryIdByPublicId($trackId);
        if ($libraryId === null) {
            throw new \InvalidArgumentException('Track library not found.');
        }

        try {
            return $this->mediaFiles->resolve($libraryId, $song->getPath());
        } catch (LibraryMediaFileRefusedException $refusal) {
            throw new ConflictException('Playback media is unavailable.', ['reason' => 'media_unavailable'], $refusal);
        }
    }

    public function getTrackMetadata(PublicId $trackId): TrackStreamMetadata
    {
        $song = $this->findSong($trackId);
        $filename = basename($song->getPath());

        return new TrackStreamMetadata(
            publicId: $song->getPublicId()->toString(),
            filename: $filename,
            filePath: $song->getPath(),
            mimeType: MediaContainer::identify(MediaKind::Audio, $song->getContainerFormat(), pathinfo($filename, PATHINFO_EXTENSION))?->mediaType()
                ?? 'application/octet-stream',
            size: $song->getSize(),
            codec: $song->getCodec(),
            bitrate: $song->getBitrate(),
            sampleRate: $song->getSampleRate(),
            channels: $song->getChannels(),
            length: $song->getLength(),
            containerFormat: $song->getContainerFormat(),
            streamIndex: $song->getStreamIndex(),
            sourceHash: $song->getHash(),
        );
    }

    public function getLibraryIdForTrack(PublicId $trackId): ?Uuid
    {
        return $this->songRepository->getLibraryIdByPublicId($trackId);
    }

    public function getLibraryIdsForTracks(array $trackIds): array
    {
        return $this->songRepository->getLibraryIdsByPublicIds($trackIds);
    }

    public function getTrackId(PublicId $trackId): ?Uuid
    {
        return $this->songRepository->findByPublicId($trackId)?->getId();
    }

    private function findSong(PublicId $trackId): Song
    {
        $song = $this->songRepository->findByPublicId($trackId);

        if ($song === null) {
            throw new \InvalidArgumentException(sprintf('Track not found: %s', $trackId->toString()));
        }

        return $song;
    }
}
