<?php

declare(strict_types=1);

namespace App\Reading\Domain\Model;

use App\Reading\Domain\ValueObject\IssueDesignation;
use App\Reading\Domain\ValueObject\IssueKind;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use InvalidArgumentException;

/** One number of a publication. Its files are IssueCopy rows, and members' positions belong to it. */
final class Issue
{
    private function __construct(private IssueState $state)
    {
    }

    public static function create(Publication $publication, IssueDesignation $designation, IssueKind $kind): self
    {
        $now = new DateTimeImmutable();

        return new self(new IssueState(
            id: new Uuid(),
            publicId: new PublicId(),
            libraryId: $publication->getLibraryId(),
            publicationId: $publication->getId(),
            kind: $kind,
            designation: $designation,
            designationLocked: false,
            publicationLocked: false,
            createdAt: $now,
            updatedAt: $now,
        ));
    }

    public static function reconstitute(IssueState $state): self
    {
        return new self($state);
    }

    /**
     * Takes what the names of its files say, unless an administrator corrected it.
     *
     * @return bool whether the issue changed
     */
    public function designateFromNames(IssueDesignation $designation): bool
    {
        if ($this->state->designationLocked || $designation->equals($this->state->designation)) {
            return false;
        }
        $this->state->designation = $designation;
        $this->state->updatedAt = new DateTimeImmutable();

        return true;
    }

    /**
     * Follows the title a renamed file states, unless an administrator placed the issue.
     *
     * @return bool whether the issue changed
     */
    public function followTitle(Publication $publication): bool
    {
        if ($this->state->publicationLocked || $publication->getId()->equals($this->state->publicationId)) {
            return false;
        }
        $this->placeIn($publication);

        return true;
    }

    /** Corrects the designation for good: no file name changes it afterwards. */
    public function correct(IssueDesignation $designation): void
    {
        $this->state->designation = $designation;
        $this->state->designationLocked = true;
        $this->state->updatedAt = new DateTimeImmutable();
    }

    /** Places the issue under a title of its library for good. */
    public function placeUnder(Publication $publication): void
    {
        $this->placeIn($publication);
        $this->state->publicationLocked = true;
    }

    /** Whether an administrator decided what the issue is or under which title it stands. */
    public function isCorrected(): bool
    {
        return $this->state->designationLocked || $this->state->publicationLocked;
    }

    public function getId(): Uuid
    {
        return $this->state->id;
    }

    public function getPublicId(): PublicId
    {
        return $this->state->publicId;
    }

    public function getPublicationId(): Uuid
    {
        return $this->state->publicationId;
    }

    public function getLibraryId(): Uuid
    {
        return $this->state->libraryId;
    }

    public function getKind(): IssueKind
    {
        return $this->state->kind;
    }

    public function getDesignation(): IssueDesignation
    {
        return $this->state->designation;
    }

    public function getState(): IssueState
    {
        return $this->state;
    }

    private function placeIn(Publication $publication): void
    {
        if (!$publication->getLibraryId()->equals($this->state->libraryId)) {
            throw new InvalidArgumentException('An issue cannot move to a title of another library.');
        }
        $this->state->publicationId = $publication->getId();
        $this->state->updatedAt = new DateTimeImmutable();
    }
}
