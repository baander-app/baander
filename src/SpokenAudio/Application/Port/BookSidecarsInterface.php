<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Port;

use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Domain\ValueObject\BookFacts;

/** The files that describe a book, in its folder or beside an audio file. Paths are absolute, as the scanner stored them. */
interface BookSidecarsInterface
{
    /** What `metadata.json`, an OPF file, `desc.txt` and `reader.txt` say, in this order. */
    public function describe(Uuid $libraryId, string $folder): BookFacts;

    /** The bytes of `cover` or `folder`, a JPEG, PNG or WebP picture. */
    public function picture(Uuid $libraryId, string $folder): ?string;

    /** The text of the cue sheet that has the name of the audio file. */
    public function cueSheet(Uuid $libraryId, string $audioPath): ?string;
}
