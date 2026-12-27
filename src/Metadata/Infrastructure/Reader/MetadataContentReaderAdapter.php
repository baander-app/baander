<?php

declare(strict_types=1);

namespace App\Metadata\Infrastructure\Reader;

use App\Catalog\Application\Port\MetadataContentReaderPortInterface;
use App\Shared\Application\Service\OpenedFile;
use App\Shared\Infrastructure\Filesystem\OpenedFileStream;
use Baander\MediaMetadata\Model\ExtractedMetadata;
use Baander\MediaMetadata\MetadataContentReader as PackageMetadataContentReader;

final class MetadataContentReaderAdapter implements MetadataContentReaderPortInterface
{
    public function __construct(private readonly PackageMetadataContentReader $reader)
    {
    }

    #[\Override]
    public function readMetadata(string $path): ?ExtractedMetadata
    {
        $file = OpenedFile::at($path);

        return $file === null ? null : $this->reader->readMetadata(OpenedFileStream::url($file));
    }

    /** @param string $path a path to a file the caller holds open */
    public function readAs(string $path, string $format): ?ExtractedMetadata
    {
        return $this->reader->readAs($path, $format);
    }
}
