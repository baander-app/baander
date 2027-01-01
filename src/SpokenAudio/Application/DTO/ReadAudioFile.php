<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\DTO;

use App\Shared\Domain\ValueObject\MediaContainer;
use App\SpokenAudio\Domain\ValueObject\AudioFileContents;
use App\SpokenAudio\Domain\ValueObject\Chapter;

/** What was read from an audio file and the cue sheet beside it, before any of it is stored. */
final readonly class ReadAudioFile
{
    /**
     * @param list<Chapter> $chapters  as the file lists them, in the order of time, also past its end
     * @param ?string       $coverHash digest of the picture in the file, when it can be a cover
     * @param ?MediaContainer $container of a readable file, by what is in it and not by its name
     */
    public function __construct(
        public AudioFileContents $contents,
        public array $chapters = [],
        public ?string $coverHash = null,
        public ?MediaContainer $container = null,
    ) {}
}
