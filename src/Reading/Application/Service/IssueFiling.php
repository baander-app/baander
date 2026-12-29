<?php

declare(strict_types=1);

namespace App\Reading\Application\Service;

use App\Reading\Application\DTO\PreparedIssueFile;
use App\Reading\Domain\Model\Issue;
use App\Reading\Domain\Model\IssueCopy;
use App\Reading\Domain\Model\Publication;
use App\Reading\Domain\Repository\PublicationRepositoryInterface;
use App\Reading\Domain\Service\IssueNameParser;
use App\Reading\Domain\Service\PublicationTitleKey;
use App\Reading\Domain\ValueObject\IssueContents;
use App\Reading\Domain\ValueObject\IssueDesignation;
use App\Reading\Domain\ValueObject\ParsedIssueName;
use App\Shared\Domain\Model\Uuid;

/**
 * Files a PDF under its title and issue. The title comes from the file's name. A file joins the
 * issue of another one when their title, page count and cover agree, because two suppliers can name
 * one issue by its date and by its week. The caller holds the library's lock in an open transaction.
 */
final readonly class IssueFiling
{
    public function __construct(
        private PublicationRepositoryInterface $publications,
        private IssueCoverStore $covers,
        private IssueNameParser $names,
        private PublicationTitleKey $keys,
    ) {
    }

    /** @return Uuid|null the image of a cover that the file no longer has */
    public function file(Uuid $libraryId, PreparedIssueFile $entry): ?Uuid
    {
        if ($entry->cover !== null) {
            $this->covers->save($entry->cover);
        }
        $copy = $entry->copyId === null ? null : $this->publications->findCopy($entry->copyId);
        if ($copy === null) {
            $this->add($libraryId, $entry);

            return null;
        }

        return $this->update($libraryId, $copy, $entry);
    }

    /** Names the issue after all of its files, the oldest first. */
    public function designate(Issue $issue): void
    {
        $designation = new IssueDesignation();
        foreach ($this->publications->findCopiesOfIssue($issue->getId()) as $copy) {
            $designation = $designation->completedFrom($this->nameOf($copy->getPath())->designation);
        }
        if ($issue->designateFromNames($designation)) {
            $this->publications->saveIssue($issue);
        }
    }

    private function add(Uuid $libraryId, PreparedIssueFile $entry): void
    {
        $name = $this->nameOf($entry->file->absolutePath);
        $contents = self::contents($entry);
        $publication = $this->publicationTitled($libraryId, $name->title);
        $issue = $this->issueHolding($publication, $contents);
        if ($issue === null) {
            $issue = Issue::create($publication, $name->designation);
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

    private function update(Uuid $libraryId, IssueCopy $copy, PreparedIssueFile $entry): ?Uuid
    {
        $renamed = $copy->getPath() !== $entry->file->absolutePath;
        $name = $this->nameOf($entry->file->absolutePath);
        if ($renamed) {
            $copy->relocate($entry->file->absolutePath, $entry->file->relativePath, $name->hasIssue());
        }
        $replacedCover = null;
        if ($entry->read !== null) {
            $replacedCover = $copy->getContents()->coverImageId;
            $copy->replaceContents($entry->file->hash, $entry->file->size, self::contents($entry));
            $this->publications->replaceText($copy, $entry->read->texts);
        }
        if (!$renamed && $entry->read === null) {
            return null;
        }
        $this->publications->saveCopy($copy);

        $issue = $this->publications->findIssue($copy->getIssueId());
        if ($issue === null) {
            return $replacedCover;
        }
        if ($renamed && count($this->publications->findCopiesOfIssue($issue->getId())) === 1) {
            if ($issue->followTitle($this->publicationTitled($libraryId, $name->title))) {
                $this->publications->saveIssue($issue);
            }
        }
        $this->designate($issue);

        return $replacedCover;
    }

    private function nameOf(string $path): ParsedIssueName
    {
        return basename($path) |> $this->names->parse(...);
    }

    private function publicationTitled(Uuid $libraryId, string $title): Publication
    {
        $key = $this->keys->of($title);
        $publication = $this->publications->findByTitleKey($libraryId, $key);
        if ($publication === null) {
            $publication = Publication::create($libraryId, $key, $title);
            $this->publications->add($publication);

            return $publication;
        }
        $spelling = $this->keys->preferredSpelling($publication->getTitle(), $title);
        if ($spelling !== $publication->getTitle()) {
            $publication->respell($spelling);
            $this->publications->save($publication);
        }

        return $publication;
    }

    private function issueHolding(Publication $publication, IssueContents $contents): ?Issue
    {
        if ($contents->cover === null) {
            return null;
        }
        $copy = array_find(
            $this->publications->findCopiesWithPages($publication->getId(), count($contents->pageSizes)),
            static fn (IssueCopy $copy): bool => $copy->getContents()->holdsSameIssueAs($contents),
        );

        return $copy === null ? null : $this->publications->findIssue($copy->getIssueId());
    }

    private static function contents(PreparedIssueFile $entry): IssueContents
    {
        $read = $entry->read ?? throw new \LogicException('A file without a stored copy has to be read.');

        return new IssueContents($read->condition, $read->pageSizes, $read->hasText(), $read->cover, $entry->cover?->getId());
    }
}
