<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure\Doctrine;

use App\Shared\Application\Port\LibraryDeletionParticipantInterface;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Doctrine\LibraryRows;
use Doctrine\DBAL\Connection;

/**
 * Deletes the audiobooks of a library, or its episodes and then the emptied shows, with what members listen to
 * and chose for a show. The feeds go with the first part: a reading would take a deleted episode for a new one, file it
 * again and announce it.
 */
final readonly class SpokenAudioLibraryDeletion implements LibraryDeletionParticipantInterface
{
    public function __construct(private Connection $connection)
    {
    }

    #[\Override]
    public function lockSome(Uuid $libraryId, int $most): ?\Closure
    {
        LibraryLock::hold($this->connection, $libraryId);
        $delete = new LibraryRows($this->connection, 'audiobooks', $most)->lockSome($libraryId)
            ?? new LibraryRows($this->connection, 'podcast_episodes', $most)->lockSome($libraryId)
            ?? new LibraryRows($this->connection, 'podcast_shows', $most)->lockSome($libraryId);

        return $delete === null ? null : function () use ($libraryId, $delete): void {
            $this->connection->executeStatement('DELETE FROM podcast_feeds WHERE library_id = :library', ['library' => $libraryId->toString()]);
            $delete();
        };
    }
}
