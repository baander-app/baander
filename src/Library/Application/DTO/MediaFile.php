<?php

declare(strict_types=1);

namespace App\Library\Application\DTO;

use App\Shared\Domain\ValueObject\DocumentFormat;
use App\Shared\Domain\ValueObject\MediaContainer;
use App\Shared\Domain\ValueObject\MediaKind;

final readonly class MediaFile
{
    public const array VIDEO_SIDECAR_EXTENSIONS = ['nfo', 'jpg', 'jpeg', 'png', 'webp', 'srt', 'ass', 'vtt'];

    /** The files that describe the audiobook in whose folder they lie; a cue sheet has the name of its audio file. */
    private const string AUDIOBOOK_SIDECAR = '~(?:^|/)(?:metadata\.json|desc\.txt|reader\.txt|(?:cover|folder)\.(?:jpe?g|png|webp)|[^/]+\.(?:opf|cue))$~iD';

    /** The files that describe the episode whose name they have, or the show in whose folder they lie. */
    private const string PODCAST_SIDECAR = '~\.(?:info\.json|nfo|jpe?g|png|webp)$~iD';

    public function __construct(
        private string $absolutePath,
        private string $relativePath,
        private string $extension,
        private int $size,
        private int $modifiedAt,
    ) {
    }

    public function getAbsolutePath(): string
    {
        return $this->absolutePath;
    }

    public function getRelativePath(): string
    {
        return $this->relativePath;
    }

    public function getExtension(): string
    {
        return $this->extension;
    }

    public function getSize(): int
    {
        return $this->size;
    }

    public function getModifiedAt(): int
    {
        return $this->modifiedAt;
    }

    public function isVideoSidecar(): bool
    {
        return self::isVideoSidecarExtension($this->extension);
    }

    public function isAudiobookSidecar(): bool
    {
        return self::isAudiobookSidecarPath($this->relativePath);
    }

    public static function isAudiobookSidecarPath(string $path): bool
    {
        return preg_match(self::AUDIOBOOK_SIDECAR, $path) === 1;
    }

    public function isPodcastSidecar(): bool
    {
        return self::isPodcastSidecarPath($this->relativePath);
    }

    public static function isPodcastSidecarPath(string $path): bool
    {
        return preg_match(self::PODCAST_SIDECAR, $path) === 1;
    }

    /** The type of a book library alone: DocumentFormat does not know it, so that no library of comics takes a book for one. */
    public static function isBookExtension(string $extension): bool
    {
        return $extension === 'epub';
    }

    public static function isPublicationExtension(string $extension): bool
    {
        return DocumentFormat::ofExtension($extension) !== null;
    }

    public static function isVideoSidecarExtension(string $extension): bool
    {
        return in_array($extension, self::VIDEO_SIDECAR_EXTENSIONS, true);
    }

    public function isAudio(): bool
    {
        return MediaContainer::forExtension($this->extension)?->kind() === MediaKind::Audio;
    }

    public function isVideo(): bool
    {
        return MediaContainer::forExtension($this->extension)?->kind() === MediaKind::Video;
    }

    public function isPublication(): bool
    {
        return self::isPublicationExtension($this->extension);
    }

    public function isBook(): bool
    {
        return self::isBookExtension($this->extension);
    }
}
