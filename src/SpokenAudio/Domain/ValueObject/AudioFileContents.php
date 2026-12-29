<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\ValueObject;

/** What an import read from an audio file. */
final readonly class AudioFileContents
{
    /**
     * @param ?string $audioHash digest of the audio packets, which a change of the tags leaves alone; null when they cannot be read
     * @param int     $length    in milliseconds; zero unless the file is readable
     * @param bool    $hasCover  whether the file holds a picture
     */
    public function __construct(
        public AudioCondition $condition,
        public ?string $audioHash = null,
        public int $length = 0,
        public ?string $codec = null,
        public ?int $streamIndex = null,
        public ?int $channels = null,
        public bool $hasCover = false,
        public AudioTags $tags = new AudioTags(),
    ) {}

    public function isReadable(): bool
    {
        return $this->condition === AudioCondition::Readable;
    }
}
