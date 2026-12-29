<?php

declare(strict_types=1);

namespace App\Library\Application\Port;

use App\Library\Application\Message\DiscoveredFile;
use App\Shared\Domain\Model\Uuid;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Imports the files that scans of one kind of library found. The context that owns the titles
 * implements it. The caller leaves out files that are gone, records the imports, reports the
 * failures, and puts the message back on its queue while a delete with files holds the library.
 */
#[AutoconfigureTag]
interface LibraryFilesIngestInterface
{
    /** @param string $libraryType a LibraryType value, as the message of a scan carries it */
    public function imports(string $libraryType): bool;

    /**
     * The files that a title plays from or is read from, by path. A missing one of them keeps its
     * availability while its folder is in doubt.
     *
     * @param list<DiscoveredFile> $files
     *
     * @return array<string, DiscoveredFile>
     */
    public function titled(Uuid $libraryId, array $files): array;

    /**
     * Writes titles only in transactions in which LibraryMediaFilesInterface::isHeldByDeleteForImport()
     * is false, and stops at the first one in which it is true.
     *
     * @param list<DiscoveredFile> $files the message's files that exist
     */
    public function import(Uuid $libraryId, string $libraryType, array $files): LibraryFilesImport;
}
