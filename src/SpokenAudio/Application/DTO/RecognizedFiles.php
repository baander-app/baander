<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\DTO;

use App\SpokenAudio\Domain\Model\StoredAudio;
use App\SpokenAudio\Domain\ValueObject\AudioFileContents;

/**
 * What the files of a message are, each list by the index of the found file.
 *
 * @template T of StoredAudio
 */
final readonly class RecognizedFiles
{
    /**
     * @param array<int, T>                 $matches  the stored file that the found one is
     * @param array<int, AudioFileContents> $contents
     * @param array<int, T>                 $twins    for a file that was not read, the stored one with the same digest
     * @param list<string>                  $unread   the paths of files that have to be read first, because no stored file has their contents any more
     */
    public function __construct(
        public array $matches,
        public array $contents,
        public array $twins,
        public array $unread,
    ) {}

    /**
     * @param array<int, T> $filedAs the row of each found file
     *
     * @return array<string, string> the ID of the stored file from which one that was not read takes its chapters, by the ID of that one
     */
    public function copies(array $filedAs): array
    {
        $copies = [];
        foreach ($this->twins as $index => $twin) {
            if (!$twin->getId()->equals($filedAs[$index]->getId())) {
                $copies[$filedAs[$index]->getId()->toString()] = $twin->getId()->toString();
            }
        }

        return $copies;
    }
}
