<?php

declare(strict_types=1);

namespace App\Reading\Domain\Repository;

use App\Reading\Domain\Model\Issue;
use App\Reading\Domain\Model\IssueCopy;
use App\Reading\Domain\Model\Publication;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

/** Keeps publications with their issues and the files that hold them. */
interface PublicationRepositoryInterface
{
    /**
     * Holds back every other writer of the library's publications until the open transaction ends, so
     * that two imports, or an import and a correction, never create one title or issue twice.
     */
    public function lockLibrary(Uuid $libraryId): void;

    public function findByTitleKey(Uuid $libraryId, string $titleKey): ?Publication;

    public function find(Uuid $id): ?Publication;

    public function findByPublicId(PublicId $publicId): ?Publication;

    public function findIssue(Uuid $id): ?Issue;

    public function findIssueByPublicId(PublicId $publicId): ?Issue;

    public function findCopy(Uuid $id): ?IssueCopy;

    public function findCopyByPublicId(PublicId $publicId): ?IssueCopy;

    /**
     * @param list<string> $paths
     *
     * @return array<string, IssueCopy> by path
     */
    public function findCopiesByPaths(Uuid $libraryId, array $paths): array;

    /**
     * @param list<string> $hashes
     *
     * @return list<IssueCopy>
     */
    public function findCopiesByHashes(Uuid $libraryId, array $hashes): array;

    /** @return list<IssueCopy> the oldest first */
    public function findCopiesOfIssue(Uuid $issueId): array;

    /** @return list<IssueCopy> of every issue of the publication whose files have this many pages, the oldest first */
    public function findCopiesWithPages(Uuid $publicationId, int $pageCount): array;

    public function add(Publication $publication): void;

    public function save(Publication $publication): void;

    public function addIssue(Issue $issue): void;

    public function saveIssue(Issue $issue): void;

    /** Removes an issue whose copies moved to another one, with the positions left in it. */
    public function removeIssue(Issue $issue): void;

    public function addCopy(IssueCopy $copy): void;

    public function saveCopy(IssueCopy $copy): void;

    /** @param list<string> $pages the text of each page; an empty one is not kept */
    public function replaceText(IssueCopy $copy, array $pages): void;
}
