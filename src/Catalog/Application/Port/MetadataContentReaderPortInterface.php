<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

use Baander\MediaMetadata\Model\ExtractedMetadata;

interface MetadataContentReaderPortInterface
{
    /**
     * @param string $path the file's real path; a link on it reads as a missing file
     *
     * @return ExtractedMetadata|null null when the file is missing or no reader knows its format
     */
    public function readMetadata(string $path): ?ExtractedMetadata;
}
