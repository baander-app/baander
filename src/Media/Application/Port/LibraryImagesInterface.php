<?php

declare(strict_types=1);

namespace App\Media\Application\Port;

use App\Shared\Domain\Model\Uuid;

/**
 * The files of a library's stored images: album covers, uploaded movie artwork and the copies of
 * local video artwork. The image records go with the library through their foreign key, so a library
 * delete reads the paths first and deletes the files after its commit.
 */
interface LibraryImagesInterface
{
    /** @return list<string> the storage path of each image of the library */
    public function paths(Uuid $libraryId): array;

    /**
     * Queues the deletion of the files and their WebP derivatives for a worker. A failure to queue
     * is logged, not thrown: the records are gone, and no owner is left for the files.
     *
     * @param list<string> $paths storage paths whose image records are deleted
     */
    public function deleteFiles(array $paths): void;
}
