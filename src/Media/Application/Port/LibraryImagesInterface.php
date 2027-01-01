<?php

declare(strict_types=1);

namespace App\Media\Application\Port;

use App\Shared\Domain\Model\Uuid;

/**
 * A library's stored images: album covers, uploaded movie artwork and the copies of local video artwork.
 * Their records would go with the library through their foreign key, but each one also clears ten references
 * to it, so the records of a large library take seconds and go in parts. The files of a part are deleted
 * after its commit.
 */
interface LibraryImagesInterface
{
    /**
     * Deletes some image records of the library in the caller's transaction, which must be open.
     *
     * @return list<string> their storage paths; none when the library has no image left
     */
    public function deleteSome(Uuid $libraryId, int $most): array;

    /**
     * Queues the deletion of the files and their WebP derivatives for a worker. A failure to queue
     * is logged, not thrown: the records are gone, and no owner is left for the files.
     *
     * @param list<string> $paths storage paths whose image records are deleted
     */
    public function deleteFiles(array $paths): void;
}
