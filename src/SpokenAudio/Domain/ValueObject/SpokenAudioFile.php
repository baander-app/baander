<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\ValueObject;

/** An audio file of a library with those of its tags that tell which book or show it belongs to. */
final readonly class SpokenAudioFile
{
    /** @param string $path below the library's folder, with `/` between the folders */
    public function __construct(
        public string $path,
        public ?string $album = null,
        public ?string $title = null,
        public ?string $artist = null,
        public ?string $albumArtist = null,
        public ?string $composer = null,
        public ?string $narrator = null,
        public ?int $track = null,
        public ?int $disc = null,
        public ?string $series = null,
        public ?string $part = null,
        public ?string $date = null,
    ) {}

    /** The folder of the file, empty in the library's own folder. */
    public function folder(): string
    {
        return self::folderAbove($this->path);
    }

    /** The file's name without its folders and its extension. */
    public function stem(): string
    {
        return pathinfo($this->path, PATHINFO_FILENAME);
    }

    public function extension(): string
    {
        return pathinfo($this->path, PATHINFO_EXTENSION);
    }

    /** The folder that holds the file or folder, empty for the library's own folder. */
    public static function folderAbove(string $path): string
    {
        $separator = strrpos($path, '/');

        return $separator === false ? '' : substr($path, 0, $separator);
    }
}
