<?php

declare(strict_types=1);

namespace App\Recommendation\Application\Service;

use App\Library\Application\Port\LibraryMediaFileResolverInterface;
use App\Recommendation\Application\DTO\SongToMeasure;
use App\Recommendation\Application\Port\SongSoundStoreInterface;
use App\Recommendation\Domain\Sound\SoundFeatures;
use App\Recommendation\Domain\Sound\SoundMeasure;
use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\Port\Sound\SoundPicture;
use App\Transcode\Application\Port\Sound\SoundPictureException;
use App\Transcode\Application\Port\Sound\SoundPicturePort;
use InvalidArgumentException;

/** Listens to a song's file and keeps its sound. */
final readonly class SongSoundMeter
{
    public function __construct(
        private LibraryMediaFileResolverInterface $libraryFiles,
        private SoundPicturePort $painter,
        private SongSoundStoreInterface $sounds,
    ) {
    }

    /**
     * @return bool whether the song has a sound now; false when its file is away, or holds nothing to measure
     *
     * @throws SoundPictureException when the file could not be read for a reason that is not in the file
     */
    public function measure(SongToMeasure $song): bool
    {
        try {
            $path = $this->libraryFiles->resolve(Uuid::fromString($song->libraryId), $song->path);
        } catch (InvalidArgumentException) {
            // The file is gone, its drive is away, or it lies outside the library: a later round tries again.
            return false;
        }

        $sound = $this->listen($path, $song);
        $this->sounds->keep($song, SoundMeasure::VERSION, $sound);

        return $sound !== null;
    }

    /** @return list<float>|null null when the file cannot be decoded or is too short */
    private function listen(string $path, SongToMeasure $song): ?array
    {
        try {
            $picture = $this->painter->draw($path, $song->streamIndex, $song->seconds);

            return SoundFeatures::of($picture->levels, SoundPicture::BANDS, SoundPicture::COLUMNS_PER_PART) |> SoundMeasure::measure(...);
        } catch (SoundPictureException $error) {
            return $error->sourceFailure ? null : throw $error;
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
