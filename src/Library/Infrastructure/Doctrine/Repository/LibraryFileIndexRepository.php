<?php

declare(strict_types=1);

namespace App\Library\Infrastructure\Doctrine\Repository;

use App\Library\Domain\Repository\LibraryFileIndexRepositoryInterface;
use App\Shared\Domain\Model\Uuid;
use Closure;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;

/**
 * Writes the file index outside the unit of work, without requiring a flush. Bulk mutations
 * lock existing target rows in path order and hold them through the mutation transaction.
 * Concurrent upserts of one path resolve on the (library_id, path) unique index.
 */
final class LibraryFileIndexRepository implements LibraryFileIndexRepositoryInterface
{
    /** Paths per statement, well below PostgreSQL's 65535 bind parameters. */
    private const int PATHS_PER_STATEMENT = 1000;

    /** A file that fails this often is damaged rather than unlucky; only a full rescan tries it again. */
    private const int FAILED_IMPORT_LIMIT = 3;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function findAvailableIndexPathMapByLibrary(Uuid $libraryId): array
    {
        return $this->entityManager->getConnection()->executeQuery(
            'SELECT path, hash FROM library_file_index WHERE library_id = :libraryId AND available = true',
            ['libraryId' => $libraryId->toString()],
        )->fetchAllKeyValue();
    }

    public function findAvailablePathsByHash(Uuid $libraryId, string $hash): array
    {
        return $this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT path FROM library_file_index WHERE library_id = :library_id AND hash = :hash AND available = true ORDER BY path',
            ['library_id' => $libraryId->toString(), 'hash' => $hash],
        );
    }

    public function findAvailableSizesByLibrary(Uuid $libraryId): array
    {
        return array_map(intval(...), $this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT DISTINCT size FROM library_file_index WHERE library_id = :library_id AND available = true',
            ['library_id' => $libraryId->toString()],
        ));
    }

    public function findIndexedPathsByLibrary(Uuid $libraryId): array
    {
        return $this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT path FROM library_file_index WHERE library_id = :library_id',
            ['library_id' => $libraryId->toString()],
        );
    }

    public function findAvailabilityByPaths(Uuid $libraryId, array $paths): array
    {
        $availability = array_fill_keys($paths, false);
        $connection = $this->entityManager->getConnection();
        foreach (array_chunk(array_keys($availability), self::PATHS_PER_STATEMENT) as $chunk) {
            $rows = $connection->executeQuery(
                'SELECT path, available FROM library_file_index WHERE library_id = :library_id AND path IN (:paths)',
                ['library_id' => $libraryId->toString(), 'paths' => $chunk],
                ['paths' => ArrayParameterType::STRING],
            )->fetchAllKeyValue();
            foreach ($rows as $path => $available) {
                $availability[$path] = (bool) $connection->convertToPHPValue($available, 'boolean');
            }
        }

        return $availability;
    }

    public function findAvailableHashesByPaths(Uuid $libraryId, array $paths): array
    {
        return $this->availableHashes($libraryId, $paths, false);
    }

    public function lockAvailableHashesByPathsForImport(Uuid $libraryId, array $paths): array
    {
        if (!$this->entityManager->getConnection()->isTransactionActive()) {
            throw new LogicException('Import observation locks require an active transaction.');
        }

        return $this->availableHashes($libraryId, $paths, true);
    }

    /** @param list<string> $paths
     * @return array<string, string>
     */
    private function availableHashes(Uuid $libraryId, array $paths, bool $lock): array
    {
        $hashes = [];
        $connection = $this->entityManager->getConnection();
        foreach (array_chunk($this->orderedPaths($paths), self::PATHS_PER_STATEMENT) as $chunk) {
            $hashes += $connection->executeQuery(
                'SELECT path, hash FROM library_file_index WHERE library_id = :library_id AND path IN (:paths) AND available = true ORDER BY path COLLATE "C"' . ($lock ? ' FOR SHARE' : ''),
                ['library_id' => $libraryId->toString(), 'paths' => $chunk],
                ['paths' => ArrayParameterType::STRING],
            )->fetchAllKeyValue();
        }

        return $hashes;
    }

    public function markUnavailableByPaths(Uuid $libraryId, array $paths): void
    {
        $this->mutateExistingPaths($libraryId, $paths, 'UPDATE library_file_index SET available = false WHERE library_id = :library_id AND path IN (:paths) AND available = true');
    }

    public function findPathsDueForImport(Uuid $libraryId): array
    {
        return $this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT path FROM library_file_index WHERE library_id = :library_id AND import_due_at <= now()',
            ['library_id' => $libraryId->toString()],
        );
    }

    public function recordImports(Uuid $libraryId, array $hashes): void
    {
        $this->mutateFilesWithContent(
            $libraryId,
            $hashes,
            'UPDATE library_file_index SET import_due_at = NULL, failed_imports = 0 WHERE library_id = :library_id AND path IN (:paths)',
        );
    }

    public function recordFailedImports(Uuid $libraryId, array $hashes): void
    {
        $this->entityManager->getConnection()->transactional(fn () => $this->mutateFilesWithContent(
            $libraryId,
            $hashes,
            sprintf(
                'UPDATE library_file_index SET failed_imports = failed_imports + 1, import_due_at = CASE WHEN failed_imports + 1 < %d THEN now() END
                 WHERE library_id = :library_id AND path IN (:paths) AND import_due_at IS NOT NULL',
                self::FAILED_IMPORT_LIMIT,
            ),
        ));
    }

    public function upsert(Uuid $libraryId, string $path, string $hash, int $size, string $extension, int $modifiedAt, bool $isPublished = true): void
    {
        $this->entityManager->getConnection()->executeStatement(
            "INSERT INTO library_file_index AS known (id, library_id, path, hash, size, extension, modified_at, discovered_at, available, import_due_at)
             VALUES (:id, :library_id, :path, :hash, :size, :extension, :modified_at, now(), true, now() + CASE WHEN :is_published THEN interval '1 day' ELSE interval '0' END)
             ON CONFLICT (library_id, path) DO UPDATE
             SET hash = EXCLUDED.hash, size = EXCLUDED.size, modified_at = EXCLUDED.modified_at, discovered_at = EXCLUDED.discovered_at, available = true,
                 import_due_at = EXCLUDED.import_due_at, failed_imports = CASE WHEN known.hash = EXCLUDED.hash THEN known.failed_imports ELSE 0 END",
            [
                'id' => (new Uuid())->toString(),
                'library_id' => $libraryId->toString(),
                'path' => $path,
                'hash' => $hash,
                'size' => $size,
                'extension' => $extension,
                'modified_at' => $modifiedAt,
                'is_published' => $isPublished,
            ],
            ['is_published' => ParameterType::BOOLEAN],
        );
    }

    public function removeByPath(Uuid $libraryId, string $path): void
    {
        $this->entityManager->getConnection()->executeStatement(
            'DELETE FROM library_file_index WHERE library_id = :library_id AND path = :path',
            ['library_id' => $libraryId->toString(), 'path' => $path],
        );
    }

    public function removeByPaths(Uuid $libraryId, array $paths): void
    {
        $this->mutateExistingPaths($libraryId, $paths, 'DELETE FROM library_file_index WHERE library_id = :library_id AND path IN (:paths)');
    }

    public function deleteSome(Uuid $libraryId, int $most): bool
    {
        /** @var list<string> $paths */
        $paths = $this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT path FROM library_file_index WHERE library_id = :library LIMIT ' . $most,
            ['library' => $libraryId->toString()],
        );
        $this->removeByPaths($libraryId, $paths);

        return $paths !== [];
    }

    /** @param array<string, string> $hashes the content each path must still hold */
    private function mutateFilesWithContent(Uuid $libraryId, array $hashes, string $sql): void
    {
        $this->mutateExistingPaths($libraryId, array_keys($hashes), $sql, static fn (string $path, string $hash): bool => $hashes[$path] === $hash);
    }

    /**
     * Commits PATHS_PER_TRANSACTION files at a time. In the caller's transaction, all rows are locked before the first
     * one changes: its triggers write rows of seasons, and a lock on a further file after these could close a deadlock.
     *
     * @param list<string>                         $paths
     * @param (Closure(string, string): bool)|null $applies whether a locked row, given by its path and hash, is changed
     */
    private function mutateExistingPaths(Uuid $libraryId, array $paths, string $sql, ?Closure $applies = null): void
    {
        $ordered = $this->orderedPaths($paths);
        if (count($ordered) <= self::PATHS_PER_TRANSACTION || $this->entityManager->getConnection()->isTransactionActive()) {
            $this->mutateTogether($libraryId, $ordered, $sql, $applies);

            return;
        }
        // A scan that finds a file again between two parts has the last word.
        $discovered = array_column($this->indexedFiles($libraryId, $ordered), 'discovered_at', 'path');
        foreach (array_chunk(array_keys($discovered), self::PATHS_PER_TRANSACTION) as $part) {
            $this->mutateTogether($libraryId, $part, $sql, $applies, $discovered);
        }
    }

    /**
     * @param list<string>                         $ordered
     * @param (Closure(string, string): bool)|null $applies
     * @param array<string, string>|null           $discovered when each file was discovered, if one discovered since is left alone
     */
    private function mutateTogether(Uuid $libraryId, array $ordered, string $sql, ?Closure $applies, ?array $discovered = null): void
    {
        $connection = $this->entityManager->getConnection();
        $connection->transactional(function () use ($connection, $libraryId, $ordered, $sql, $applies, $discovered): void {
            $changed = array_filter(
                $this->indexedFiles($libraryId, $ordered, 'FOR NO KEY UPDATE'),
                static fn (array $file): bool => ($discovered === null || $discovered[$file['path']] === $file['discovered_at'])
                    && ($applies === null || $applies($file['path'], $file['hash'])),
            );
            foreach (array_chunk(array_column($changed, 'path'), self::PATHS_PER_STATEMENT) as $chunk) {
                $connection->executeStatement($sql,
                    ['library_id' => $libraryId->toString(), 'paths' => $chunk],
                    ['paths' => ArrayParameterType::STRING],
                );
            }
        });
    }

    /**
     * @param list<string>           $ordered
     * @param ''|'FOR NO KEY UPDATE' $lock
     *
     * @return list<array{path: string, hash: string, discovered_at: string}> in the order of their paths
     */
    private function indexedFiles(Uuid $libraryId, array $ordered, string $lock = ''): array
    {
        $files = [];
        foreach (array_chunk($ordered, self::PATHS_PER_STATEMENT) as $chunk) {
            /** @var list<array{path: string, hash: string, discovered_at: string}> $rows */
            $rows = $this->entityManager->getConnection()->fetchAllAssociative(
                'SELECT path, hash, discovered_at FROM library_file_index WHERE library_id = :library_id AND path IN (:paths) ORDER BY path COLLATE "C" ' . $lock,
                ['library_id' => $libraryId->toString(), 'paths' => $chunk],
                ['paths' => ArrayParameterType::STRING],
            );
            array_push($files, ...$rows);
        }

        return $files;
    }

    /** @param list<string> $paths
     * @return list<string>
     */
    private function orderedPaths(array $paths): array
    {
        $paths = array_values(array_unique($paths));
        sort($paths, SORT_STRING);

        return $paths;
    }
}
