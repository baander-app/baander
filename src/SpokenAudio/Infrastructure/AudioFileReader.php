<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure;

use App\Shared\Application\Service\OpenedFile;
use App\Shared\Domain\ValueObject\MediaContainer;
use App\Shared\Domain\ValueObject\MediaKind;
use App\Shared\Infrastructure\Filesystem\OpenedFileStream;
use App\Shared\Infrastructure\Worker\NativeExecutionException;
use App\SpokenAudio\Application\DTO\ReadAudioFile;
use App\SpokenAudio\Application\Port\AudioFileReaderInterface;
use App\SpokenAudio\Application\Service\CoverPicture;
use App\SpokenAudio\Domain\Service\WebAddress;
use App\SpokenAudio\Domain\ValueObject\AudioCondition;
use App\SpokenAudio\Domain\ValueObject\AudioFileContents;
use App\SpokenAudio\Domain\ValueObject\AudioTags;
use App\SpokenAudio\Domain\ValueObject\Chapter;
use App\Transcode\Application\DTO\AudioProbeResult;
use App\Transcode\Application\Exception\MediaProbeTimeoutException;
use App\Transcode\Application\Exception\UnsupportedMediaContainerException;
use App\Transcode\Application\Port\AudioProbePortInterface;
use App\Transcode\Application\Port\Sound\AudioDigestPort;
use Baander\MediaMetadata\MetadataContentReader;
use Baander\MediaMetadata\Model\Chapter as FileChapter;
use Baander\MediaMetadata\Model\CueSheet;
use Baander\MediaMetadata\Model\ExtractedMetadata;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/** FFprobe measures the audio, and the project's own readers take the tags, which FFprobe reports in part. */
#[AsAlias(AudioFileReaderInterface::class)]
final readonly class AudioFileReader implements AudioFileReaderInterface
{
    /** 1,000 hours, as for chapters. A container can state lengths whose milliseconds pass the largest integer. */
    private const float LONGEST_SECONDS = 1000 * 3600.0;

    public function __construct(
        private AudioProbePortInterface $probe,
        private AudioDigestPort $digests,
        private MetadataContentReader $metadata,
    ) {}

    #[\Override]
    public function read(string $path, ?string $cueSheet = null): ReadAudioFile
    {
        $probe = $this->probe($path);
        $seconds = $probe instanceof AudioProbeResult ? $probe->length() ?? 0.0 : 0.0;
        $length = $seconds < self::LONGEST_SECONDS ? (int) round($seconds * 1000) : 0;
        $metadata = $this->metadata($path);
        $tags = $metadata === null ? new AudioTags() : self::tags($metadata);
        if (!$probe instanceof AudioProbeResult || $length < 1) {
            $condition = $probe instanceof AudioCondition ? $probe : AudioCondition::Damaged;

            return new ReadAudioFile(new AudioFileContents($condition, tags: $tags));
        }

        // Without a length the lists stay whole: some programs write that of the book into each of its files.
        $chapters = $metadata?->getChapters(INF) ?: ($cueSheet === null ? [] : CueSheet::chapters($cueSheet, INF));
        $cover = $metadata?->getFrontCover()?->getImageData();

        return new ReadAudioFile(
            new AudioFileContents(
                condition: AudioCondition::Readable,
                audioHash: $this->digests->digest($path, $probe->streamIndex),
                length: $length,
                codec: $probe->codec,
                streamIndex: $probe->streamIndex,
                channels: $probe->channels,
                hasCover: $cover !== null,
                tags: $tags,
            ),
            array_map(static fn (FileChapter $chapter): Chapter => self::chapter($chapter, $tags->feedUrl), $chapters),
            CoverPicture::of($cover)?->hash(),
            MediaContainer::identify(MediaKind::Audio, $probe->containerFormat, pathinfo($path, PATHINFO_EXTENSION), audioCodecs: [$probe->codec]),
        );
    }

    #[\Override]
    public function audioHash(string $path): ?string
    {
        $probe = $this->probe($path);

        return $probe instanceof AudioProbeResult ? $this->digests->digest($path, $probe->streamIndex) : null;
    }

    #[\Override]
    public function picture(string $path): ?string
    {
        return $this->metadata($path)?->getFrontCover()?->getImageData();
    }

    private function probe(string $path): AudioProbeResult|AudioCondition
    {
        if (OpenedFile::at($path) === null) {
            throw new RuntimeException('The file cannot be opened.');
        }

        try {
            return $this->probe->probeAudio($path);
        } catch (UnsupportedMediaContainerException) {
            return AudioCondition::Unsupported;
        } catch (NativeExecutionException|MediaProbeTimeoutException $failure) {
            // Neither is about the file. The import counts it as failed, and the next scan reads it again.
            throw $failure;
        } catch (RuntimeException) {
            return AudioCondition::Damaged;
        }
    }

    private function metadata(string $path): ?ExtractedMetadata
    {
        $file = OpenedFile::at($path);

        return $file === null ? null : OpenedFileStream::url($file) |> $this->metadata->readMetadata(...);
    }

    private static function tags(ExtractedMetadata $metadata): AudioTags
    {
        $year = $metadata->getYear();
        $feed = OutsideText::clean($metadata->getFeedUrl());
        $line = static fn (?string $text): ?string => WebAddress::withoutFeed(OutsideText::clean($text), $feed);
        $names = static fn (array $names): array => array_map($line, $names) |> OutsideText::cleanAll(...);
        $prose = static fn (?string $text): ?string => OutsideText::prose($text) |> $line;
        $description = $prose($metadata->getLongDescription());

        return new AudioTags(
            album: $line($metadata->getAlbum()),
            title: $line($metadata->getTitle()),
            subtitle: $prose($metadata->getSubtitle()),
            artists: $names($metadata->getIndividualArtists() ?: $metadata->getArtists()),
            albumArtists: $names($metadata->getAlbumArtists()),
            narrators: $names($metadata->getNarrators()),
            track: $metadata->getTrackNumber(),
            disc: $metadata->getDiscNumber(),
            series: $line($metadata->getSeries()),
            part: $line($metadata->getSeriesPlace()),
            date: $metadata->getReleasedAt() ?? ($year === null ? null : sprintf('%04d', $year)),
            publisher: $line($metadata->getPublisher()),
            description: $description,
            asin: OutsideText::clean($metadata->getAsin()),
            isbn: OutsideText::clean($metadata->getIsbn()),
            comment: $description === null ? $prose($metadata->getComment()) : null,
            season: $metadata->getSeason(),
            episode: $metadata->getEpisode(),
            feedUrl: $feed,
            episodeId: OutsideText::clean($metadata->getEpisodeId()),
        );
    }

    private static function chapter(FileChapter $chapter, ?string $feed): Chapter
    {
        return new Chapter(
            WebAddress::withoutFeed(OutsideText::clean($chapter->title), $feed),
            (int) round($chapter->startSeconds * 1000),
            is_infinite($chapter->endSeconds) ? Chapter::OPEN_END : (int) round($chapter->endSeconds * 1000),
        );
    }
}
