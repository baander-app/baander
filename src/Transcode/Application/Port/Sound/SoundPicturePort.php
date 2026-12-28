<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port\Sound;

interface SoundPicturePort
{
    /**
     * Draws up to two minutes of a song, from its 30th second when it is long enough.
     *
     * @param int|null   $streamIndex the audio stream; null for the file's first
     * @param float|null $seconds     the song's length; null when it is unknown
     *
     * @throws SoundPictureException
     */
    public function draw(string $path, ?int $streamIndex, ?float $seconds): SoundPicture;
}
