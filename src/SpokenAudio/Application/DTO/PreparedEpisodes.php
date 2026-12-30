<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\DTO;

use App\SpokenAudio\Domain\ValueObject\ShowFacts;

/** Audio files of one show with everything that had to happen before the transaction that files them. */
final readonly class PreparedEpisodes
{
    /**
     * @param string                       $root       the library's folder
     * @param string                       $folder     of the show, below the library's
     * @param string                       $folderName which names a show that nothing else names
     * @param ShowFacts                    $described  what the files in the folder say of the show
     * @param list<PreparedAudioFile>      $files
     * @param list<string>                 $leftPaths  the paths of stored episodes with the same audio at which it is no longer
     * @param array<string, BesideEpisode> $beside     by the path of the audio file
     */
    public function __construct(
        public string $root,
        public string $folder,
        public string $folderName,
        public ShowFacts $described,
        public array $files = [],
        public array $leftPaths = [],
        public array $beside = [],
    ) {}

    /** The folder of the show on the disk. */
    public function path(): string
    {
        return rtrim("{$this->root}/{$this->folder}", '/');
    }

    /** @param array<string, BesideEpisode> $beside */
    public function beside(array $beside): self
    {
        return clone($this, ['beside' => $beside]);
    }

    /**
     * @param list<PreparedAudioFile> $files
     * @param list<string>            $leftPaths
     */
    public function of(array $files, array $leftPaths): self
    {
        return clone($this, ['files' => $files, 'leftPaths' => $leftPaths]);
    }
}
