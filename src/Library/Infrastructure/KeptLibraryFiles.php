<?php

declare(strict_types=1);

namespace App\Library\Infrastructure;

use App\Library\Application\Message\DiscoveredFile;
use App\Library\Application\Port\KeptLibraryFilesInterface;
use App\Library\Domain\Repository\LibraryFileIndexRepositoryInterface;
use App\Library\Domain\Repository\LibraryRepositoryInterface;
use App\Shared\Domain\Model\Uuid;

final readonly class KeptLibraryFiles implements KeptLibraryFilesInterface
{
    public function __construct(
        private LibraryRepositoryInterface $libraries,
        private LibraryFileIndexRepositoryInterface $index,
    ) {
    }

    public function folder(Uuid $libraryId): ?string
    {
        $library = $this->libraries->findByUuid($libraryId);

        return $library?->isKept() === true ? $library->getPath()->toString() : null;
    }

    public function record(Uuid $libraryId, DiscoveredFile $file): void
    {
        $this->index->upsert($libraryId, $file->absolutePath, $file->hash, $file->size, $file->extension, $file->modifiedAt);
        $this->index->recordImports($libraryId, [$file->absolutePath => $file->hash]);
    }

    public function forget(Uuid $libraryId, array $paths): void
    {
        $this->index->removeByPaths($libraryId, $paths);
    }
}
