<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port\Sound;

use RuntimeException;

interface AudioDigestPort
{
    /**
     * A digest of the packets of one audio stream. It stays the same when a program changes the tags,
     * the pictures or the chapters of the file, and when it writes the stream into another file of the
     * same kind.
     *
     * @throws RuntimeException when the stream cannot be read
     */
    public function digest(string $path, int $streamIndex): string;
}
