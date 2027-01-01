<?php

declare(strict_types=1);

namespace App\Reading\Infrastructure\Doctrine;

use App\Reading\Domain\Repository\PublicationRepositoryInterface;
use App\Shared\Application\Port\LibraryDeletionParticipantInterface;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Doctrine\LibraryRows;
use Doctrine\DBAL\Connection;

/** Deletes the issues of a library, with the members' positions and marks in them, and then the emptied titles. */
final readonly class ReadingLibraryDeletion implements LibraryDeletionParticipantInterface
{
    public function __construct(
        private PublicationRepositoryInterface $publications,
        private Connection $connection,
    ) {
    }

    #[\Override]
    public function lockSome(Uuid $libraryId, int $most): ?\Closure
    {
        $this->publications->lockLibrary($libraryId);

        return new LibraryRows($this->connection, 'publication_issues', $most)->lockSome($libraryId)
            ?? new LibraryRows($this->connection, 'publications', $most)->lockSome($libraryId);
    }
}
