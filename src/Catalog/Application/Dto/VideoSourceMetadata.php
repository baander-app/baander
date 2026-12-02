<?php

declare(strict_types=1);

namespace App\Catalog\Application\Dto;

use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\DiscTitle;

final readonly class VideoSourceMetadata
{
    /**
     * @param string $filename the name the library lists, whose extension the import checked
     * @param string $mimeType the container table's type for the probed format and that extension,
     *                         `application/octet-stream` when neither names a video container
     * @param list<array<string, mixed>> $audioStreams
     * @param array<string, mixed>|null $colorSpace
     * @param string $hash the identity a presentation of this source is derived from: the file's content
     *                     hash, or for a disc title a digest of the title and its confirmed disc metadata
     * @param DiscTitle|null $discTitle the selected title of a disc backup; `filePath` is then the path FFmpeg
     *                                  opens, confined to the library: the ISO image, the `VIDEO_TS` folder
     *                                  of a DVD folder, or the folder that holds a Blu-ray `BDMV`
     * @param list<float> $chapterStarts a disc title's chapter starts in seconds on its timeline, chapter N at
     *                                   index N-1, as the disc's title table states them; empty for a file
     * @param list<array{search: float, start: float}> $entryPoints the times a DVD time search reaches exactly
     *                                   in the title, each with where the keyframe it lands on plays; empty when
     *                                   the disc reader listed none
     */
    public function __construct(
        public Uuid $videoId,
        public string $publicId,
        public string $filePath,
        public string $filename,
        public int $size,
        public string $mimeType,
        public string $hash,
        public ?string $containerFormat,
        public ?string $videoCodec,
        public ?int $videoStreamIndex,
        public array $audioStreams,
        public ?int $width,
        public ?int $height,
        public ?float $framerate,
        public ?float $duration,
        public ?float $containerStartTime = null,
        public ?float $videoStartTime = null,
        public ?string $videoTimeBase = null,
        public ?string $pixFmt = null,
        public ?array $colorSpace = null,
        public ?string $colorRange = null,
        public ?float $sourceTimestampOrigin = null,
        public bool $hasSubtitles = false,
        public ?Uuid $libraryId = null,
        public ?string $indexedPath = null,
        public ?DiscTitle $discTitle = null,
        public array $chapterStarts = [],
        public array $entryPoints = [],
    ) {
    }
}
