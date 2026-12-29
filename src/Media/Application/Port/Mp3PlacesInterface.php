<?php

declare(strict_types=1);

namespace App\Media\Application\Port;

interface Mp3PlacesInterface
{
    /**
     * Whether players miss a place in the MP3 file: its bit rate varies, so that they go by a table
     * with steps of many seconds, or it has no length header, so that they estimate.
     */
    public function areInexact(string $path): bool;
}
