<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\DTO;

use App\SpokenAudio\Domain\ValueObject\BookFacts;

/** The audio files of a message with everything that had to happen before the transaction that files them. */
final readonly class PreparedBooks
{
    /**
     * @param list<PreparedAudioFile>  $files
     * @param list<string>             $leftPaths the paths of stored files with the same audio at which it is no longer
     * @param array<string, BookFacts> $described what the files beside the audio say, by the folder below the library's
     */
    public function __construct(
        public array $files,
        public array $leftPaths,
        public array $described,
    ) {}
}
