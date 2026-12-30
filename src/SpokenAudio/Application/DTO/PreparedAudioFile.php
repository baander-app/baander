<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\DTO;

use App\Library\Application\Message\DiscoveredFile;

final readonly class PreparedAudioFile
{
    /** @param ReadAudioFile|null $read null when a stored file has the same contents */
    public function __construct(
        public DiscoveredFile $file,
        public ?ReadAudioFile $read = null,
    ) {}

    /**
     * @param list<self> $files
     *
     * @return list<string> the digests of the audio of those that were read
     */
    public static function audioHashes(array $files): array
    {
        return array_map(static fn (self $file): ?string => $file->read?->contents->audioHash, $files)
            |> (static fn (array $hashes): array => array_filter($hashes, is_string(...)))
            |> array_values(...);
    }
}
