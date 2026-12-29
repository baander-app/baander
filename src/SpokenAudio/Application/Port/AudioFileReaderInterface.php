<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Port;

use App\SpokenAudio\Application\DTO\ReadAudioFile;
use RuntimeException;

/** Paths are absolute and resolved. */
interface AudioFileReaderInterface
{
    /**
     * Reads the length, the tags, the chapters and the digest of the audio. A file that cannot be
     * played is read as well, with the reason.
     *
     * @param string|null $cueSheet the text of the cue sheet beside the file, for one without chapters
     *
     * @throws RuntimeException when the file cannot be opened or a program could not be run on it
     */
    public function read(string $path, ?string $cueSheet = null): ReadAudioFile;

    /** The digest of the audio alone; null when the file holds none that can be played. */
    public function audioHash(string $path): ?string;

    /** The bytes of the front cover, or of the first picture without one. */
    public function picture(string $path): ?string;
}
