<?php

declare(strict_types=1);

namespace App\Reading\Application\Service;

use App\Library\Application\Port\LibraryMediaFilesInterface;
use App\Reading\Application\DTO\FiledIssueFile;
use App\Reading\Application\DTO\IssueFileOutcome;
use App\Reading\Application\DTO\PreparedIssueFile;
use App\Reading\Application\Port\PageMarkStoreInterface;
use App\Reading\Application\Port\ReadingPositionStoreInterface;
use App\Reading\Domain\Model\Issue;
use App\Reading\Domain\Model\IssueCopy;
use App\Reading\Domain\Model\Publication;
use App\Reading\Domain\Repository\PublicationRepositoryInterface;
use App\Reading\Domain\Service\IssueFileNaming;
use App\Reading\Domain\Service\PublicationTitleKey;
use App\Reading\Domain\ValueObject\IssueContents;
use App\Reading\Domain\ValueObject\IssueDesignation;
use App\Reading\Domain\ValueObject\IssueFileType;
use App\Reading\Domain\ValueObject\IssueKind;
use App\Reading\Domain\ValueObject\ParsedIssueName;
use App\Shared\Domain\Model\Uuid;
use LogicException;

/**
 * Files a PDF or a comic under its title and issue, as IssueFileNaming names them. A file joins the
 * issue of another one when their title, page count and cover agree, because two suppliers can name
 * one issue by its date and by its week. The caller holds the library's lock in an open transaction.
 */
final readonly class IssueFiling
{
    public function __construct(
        private PublicationRepositoryInterface $publications,
        private ReadingPositionStoreInterface $positions,
        private PageMarkStoreInterface $marks,
        private LibraryMediaFilesInterface $mediaFiles,
        private IssueCoverStore $covers,
        private IssueFileNaming $naming,
        private PublicationTitleKey $keys,
    ) {
    }

    /**
     * A file is known by its contents first and by its path second, so the reading positions and marks
     * follow a file whose name another one took.
     */
    public function file(Uuid $libraryId, PreparedIssueFile $entry): FiledIssueFile
    {
        $path = $entry->file->absolutePath;
        $atPath = $this->publications->findCopiesByPaths($libraryId, [$path])[$path] ?? null;
        $copy = $atPath?->getHash() === $entry->file->hash ? $atPath : $this->movedCopy($libraryId, $entry);
        $contents = $copy?->getContents()->isComplete() === true ? null : $entry;
        if ($contents !== null && $contents->read === null) {
            return new FiledIssueFile(IssueFileOutcome::Unread);
        }

        $formerCovers = [];
        if ($atPath !== null && $atPath !== $copy) {
            $places = $this->newPlaces($libraryId, $atPath, $copy);
            if ($copy === null && $places === [[$atPath, null]] && !$this->hasTwin($atPath)) {
                $copy = $atPath;
            } else {
                foreach ($places as [$moved, $newPath]) {
                    $formerCovers[] = $newPath === null
                        ? $this->remove($moved)
                        : $this->update($moved, $newPath, substr($newPath, strlen(self::rootOf($moved))), null);
                }
            }
        }
        if ($copy === null) {
            $this->add($libraryId, $entry);
        } else {
            $formerCovers[] = $this->update($copy, $path, $entry->file->relativePath, $contents);
        }

        return new FiledIssueFile(IssueFileOutcome::Filed, $contents !== null, array_filter($formerCovers) |> array_values(...));
    }

    /** Names the issue after all of its files, and gives its title the direction that one of them states. */
    public function designate(Issue $issue): void
    {
        $copies = $this->publications->findCopiesOfIssue($issue->getId());
        if ($issue->designateFromNames($this->naming->designationOf($issue->getKind(), $copies))) {
            $this->publications->saveIssue($issue);
        }
        $this->direct($issue, $copies);
    }

    /**
     * Turns the title of the issue when one of its files is read from right to left.
     *
     * @param list<IssueCopy>|null $copies those of the issue, unless the caller has not read them
     */
    public function direct(Issue $issue, ?array $copies = null): void
    {
        $copies ??= $this->publications->findCopiesOfIssue($issue->getId());
        if (!array_any($copies, static fn (IssueCopy $copy): bool => $copy->getContents()->stated?->rightToLeft === true)) {
            return;
        }
        $publication = $this->publications->find($issue->getPublicationId());
        if ($publication?->turnRightToLeft() === true) {
            $this->publications->save($publication);
        }
    }

    /** Moves the files, the reading positions and the marks of one issue into another, and removes it. */
    public function join(Issue $joined, Issue $issue): void
    {
        $this->hold($joined, $issue);
        $this->positions->join($joined->getId(), $issue->getId());
        $this->marks->join($joined->getId(), $issue->getId());
        foreach ($this->publications->findCopiesOfIssue($joined->getId()) as $copy) {
            $copy->moveTo($issue->getId());
            $this->publications->saveCopy($copy);
        }
        $this->publications->removeIssue($joined);
        $this->designate($issue);
    }

    /**
     * Locks the issues with all positions and then all marks in them, before the first change to any. An
     * account deletion locks those of its member in this order, while a write or a cascade reaches the
     * marks after it changed positions, and in the order of its scan.
     */
    private function hold(Issue ...$issues): void
    {
        $ids = array_map(static fn (Issue $issue): Uuid => $issue->getId(), $issues);
        $this->positions->holdAll(...$ids);
        $this->marks->holdAll(...$ids);
    }

    private function movedCopy(Uuid $libraryId, PreparedIssueFile $entry): ?IssueCopy
    {
        return array_find(
            $this->publications->findCopiesByHashes($libraryId, [$entry->file->hash]),
            static fn (IssueCopy $copy): bool => in_array($copy->getPath(), $entry->leftPaths, true),
        );
    }

    /**
     * Where the contents of a copy are now whose path another file took. Copies whose names were
     * swapped, or moved on by one, give way to each other in turn; the last one goes to a free path, to
     * that of the incoming copy, or nowhere, when a file took the place of its contents.
     *
     * @return non-empty-list<array{IssueCopy, string|null}>
     */
    private function newPlaces(Uuid $libraryId, IssueCopy $copy, ?IssueCopy $incoming): array
    {
        $places = [];
        $leaving = $incoming === null ? [] : [$incoming->getId()->toString()];
        while (true) {
            $leaving[] = $copy->getId()->toString();
            $paths = array_filter(
                $this->mediaFiles->findAvailablePathsByHash($libraryId, $copy->getHash()),
                static fn (string $path): bool => str_starts_with($path, self::rootOf($copy)),
            );
            $holders = $this->publications->findCopiesByPaths($libraryId, array_values($paths));
            $free = array_find(
                $paths,
                static fn (string $path): bool => !isset($holders[$path]) || in_array($holders[$path]->getId()->toString(), $leaving, true),
            );
            $taken = array_find($paths, static fn (string $path): bool => isset($holders[$path]) && $holders[$path]->getHash() !== $copy->getHash());
            $places[] = [$copy, $free ?? $taken];
            if ($free !== null || $taken === null) {
                return $places;
            }
            $copy = $holders[$taken];
        }
    }

    /** Whether another file of the issue has the same contents, so that the issue does not depend on this one. */
    private function hasTwin(IssueCopy $copy): bool
    {
        return array_any(
            $this->publications->findCopiesOfIssue($copy->getIssueId()),
            static fn (IssueCopy $other): bool => $other->getHash() === $copy->getHash() && !$other->getId()->equals($copy->getId()),
        );
    }

    private function add(Uuid $libraryId, PreparedIssueFile $entry): void
    {
        $contents = $this->storeCoverAndDescribe($entry);
        $name = $this->naming->of($entry->file->relativePath, $contents->stated);
        $kind = IssueFileType::of($entry->file->relativePath)->kind();
        $publication = $this->publicationNamedInFile($libraryId, $name->title);
        $issue = $this->issueHolding($publication->getId(), $kind, $name->designation, $contents);
        if ($issue === null) {
            $issue = Issue::create($publication, $name->designation, $kind);
            $this->publications->addIssue($issue);
        }
        $copy = IssueCopy::create(
            issueId: $issue->getId(),
            libraryId: $libraryId,
            path: $entry->file->absolutePath,
            relativePath: $entry->file->relativePath,
            hash: $entry->file->hash,
            size: $entry->file->size,
            nameRead: $name->hasIssue(),
            contents: $contents,
        );
        $this->publications->addCopy($copy);
        $this->publications->replaceText($copy, $entry->read->texts ?? []);
        $this->designate($issue);
    }

    /**
     * @param PreparedIssueFile|null $entry null when the copy keeps its contents
     *
     * @return Uuid|null the image of a cover that the copy gave up
     */
    private function update(IssueCopy $copy, string $path, string $relativePath, ?PreparedIssueFile $entry): ?Uuid
    {
        $renamed = $copy->getPath() !== $path;
        if (!$renamed && $entry === null) {
            return null;
        }
        $before = $copy->getContents();
        $contents = $entry === null ? $before : $this->storeCoverAndDescribe($entry);
        $formerTitle = $this->nameOf($copy)->title;
        $name = $this->naming->of($relativePath, $contents->stated);
        if ($renamed) {
            $copy->relocate($path, $relativePath, $name->hasIssue());
        }
        if ($entry !== null) {
            $copy->replaceContents($entry->file->hash, $entry->file->size, $contents, $name->hasIssue());
            $this->publications->replaceText($copy, $entry->read->texts ?? []);
        }
        $this->publications->saveCopy($copy);
        $this->place($copy, $name, isNewTitle: $renamed || $name->title !== $formerTitle, showsNewCover: $before->cover === null);

        return $entry === null ? null : $before->coverImageId;
    }

    /**
     * An issue with one file follows the title that the file has by its new name or states since; a comic with
     * several does once all of them have that title. It joins the issue it is a copy of when only now their
     * titles agree or its cover can be compared; one that an administrator corrected stays by itself.
     */
    private function place(IssueCopy $copy, ParsedIssueName $name, bool $isNewTitle, bool $showsNewCover): void
    {
        $issue = $this->publications->findIssue($copy->getIssueId()) ?? throw new LogicException('A copy has no issue.');
        $copies = $this->publications->findCopiesOfIssue($issue->getId());
        $isAlone = count($copies) === 1;
        if ($isAlone || ($isNewTitle && $issue->getKind() === IssueKind::Comic && $this->haveTitle($copies, $name->title))) {
            $moved = $isNewTitle && $issue->followTitle($this->publicationNamedInFile($issue->getLibraryId(), $name->title));
            if ($moved) {
                $this->publications->saveIssue($issue);
            }
            $other = ($moved || ($isAlone && $showsNewCover)) && !$issue->isCorrected()
                ? $this->issueHolding($issue->getPublicationId(), $issue->getKind(), $this->naming->designationOf($issue->getKind(), $copies), $copy->getContents(), except: $issue)
                : null;
            if ($other !== null) {
                $this->join($issue, $other);

                return;
            }
        }
        $this->designate($issue);
    }

    /** @param list<IssueCopy> $copies */
    private function haveTitle(array $copies, string $title): bool
    {
        $key = $this->keys->of($title);

        return array_all($copies, fn (IssueCopy $copy): bool => $this->keys->of($this->nameOf($copy)->title) === $key);
    }

    /** Removes a copy whose contents are gone and whose path another copy took, with an issue it was the last file of. */
    private function remove(IssueCopy $copy): ?Uuid
    {
        $this->publications->removeCopy($copy);
        $issue = $this->publications->findIssue($copy->getIssueId());
        if ($issue !== null && $this->publications->findCopiesOfIssue($issue->getId()) === []) {
            $this->hold($issue);
            $this->publications->removeIssue($issue);
        } elseif ($issue !== null) {
            $this->designate($issue);
        }

        return $copy->getContents()->coverImageId;
    }

    public function nameOf(IssueCopy $copy): ParsedIssueName
    {
        return $this->naming->of($copy->getRelativePath(), $copy->getContents()->stated);
    }

    /** The title, which is added when the library has none with its key: two would compete for the files that are named so. */
    public function publicationTitled(Uuid $libraryId, string $title): Publication
    {
        $key = $this->keys->of($title);
        $publication = $this->publications->findByTitleKey($libraryId, $key);
        if ($publication === null) {
            $publication = Publication::create($libraryId, $key, $title);
            $this->publications->add($publication);
        }

        return $publication;
    }

    private function publicationNamedInFile(Uuid $libraryId, string $title): Publication
    {
        $publication = $this->publicationTitled($libraryId, $title);
        $spelling = $this->keys->preferredSpelling($publication->getTitle(), $title);
        if ($spelling !== $publication->getTitle()) {
            $publication->respell($spelling);
            $this->publications->save($publication);
        }

        return $publication;
    }

    /**
     * The issue of the title that has a file of the kind with as many pages and the same cover. The chapters
     * of a comic often share their first page and their length, so there the numbers may not differ either.
     */
    private function issueHolding(Uuid $publicationId, IssueKind $kind, IssueDesignation $designation, IssueContents $contents, ?Issue $except = null): ?Issue
    {
        if ($contents->cover === null) {
            return null;
        }
        $covers = $this->publications->findCovers($publicationId, $kind, count($contents->pageSizes));
        $same = array_find(
            $covers,
            static fn (array $file): bool => $contents->cover->shows($file['cover'])
                && ($except === null || !$file['issueId']->equals($except->getId()))
                && ($kind === IssueKind::Magazine || !$file['designation']->isOtherComicThan($designation)),
        );

        return $same === null ? null : $this->publications->findIssue($same['issueId']);
    }

    private function storeCoverAndDescribe(PreparedIssueFile $entry): IssueContents
    {
        $read = $entry->read ?? throw new LogicException('A file without a stored copy has to be read.');
        if ($entry->cover !== null) {
            $this->covers->save($entry->cover);
        }

        return new IssueContents(
            condition: $read->condition,
            pageSizes: $read->pageSizes,
            hasText: $read->hasText(),
            cover: $read->cover,
            coverImageId: $entry->cover?->getId(),
            fullyRead: $read->fullyRead,
            stated: $read->stated,
        );
    }

    /** The folder of the library as it was when the copy was stored, with the separator at its end. */
    private static function rootOf(IssueCopy $copy): string
    {
        return substr($copy->getPath(), 0, -strlen($copy->getRelativePath()));
    }
}
