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
}
