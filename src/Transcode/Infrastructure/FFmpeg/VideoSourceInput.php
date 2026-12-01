<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg;

use App\Catalog\Application\Dto\VideoSourceMetadata;
use App\Shared\Domain\ValueObject\DiscTitle;
use InvalidArgumentException;

/**
 * The library video source one FFmpeg or ffprobe input opens: a media file, or one title of a disc
 * backup. A disc path is the ISO image, the `VIDEO_TS` folder of a DVD, or the folder that holds a
 * Blu-ray `BDMV`; FFmpegArguments::videoSourceClause() adds the demuxer, title and protocol options.
 */
final readonly class VideoSourceInput
{
    private function __construct(
        public string $path,
        public ?DiscTitle $discTitle,
    ) {
        if ($path === '') {
            throw new InvalidArgumentException('A video source input needs a path.');
        }
    }

    public static function file(string $path): self
    {
        return new self($path, null);
    }

    public static function disc(string $path, DiscTitle $title): self
    {
        return new self($path, $title);
    }

    public static function of(VideoSourceMetadata $source): self
    {
        return new self($source->filePath, $source->discTitle);
    }

    public function isDisc(): bool
    {
        return $this->discTitle !== null;
    }

    /** The same title at another path, such as the placeholder a presentation fingerprint is derived from. */
    public function at(string $path): self
    {
        return new self($path, $this->discTitle);
    }
}
