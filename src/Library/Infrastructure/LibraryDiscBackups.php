<?php

declare(strict_types=1);

namespace App\Library\Infrastructure;

use App\Library\Application\DTO\DiscCandidateKind;
use App\Library\Application\Message\DiscBackupObserved;
use App\Library\Application\Port\LibraryDiscBackupsInterface;
use App\Library\Application\Port\LibraryMediaFileRefusedException;
use App\Library\Application\Port\ResolvedDiscBackup;
use App\Library\Domain\Event\LibraryDiscBackupObserved;
use App\Library\Domain\Repository\LibraryRepositoryInterface;
use App\Library\Infrastructure\Doctrine\Entity\DiscBackupEntity;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Filesystem\PathOutsideBaseException;
use App\Shared\Infrastructure\Filesystem\StoragePathBoundary;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;

final readonly class LibraryDiscBackups implements LibraryDiscBackupsInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private LibraryRepositoryInterface $libraries,
        private DiscFolderWalkMemo $walks,
    ) {
    }

    public function findConfirmed(array $backupIds): array
    {
        if ($backupIds === []) {
            return [];
        }
        // Plain rows: a managed observation could answer from an identity map older than the scan.
        $rows = $this->entityManager->createQueryBuilder()
            ->select(
                'backup.id AS id',
                'IDENTITY(backup.library) AS library_id',
                'backup.relativePath AS relative_path',
                'backup.candidateKind AS kind',
                'backup.probeMetadata AS metadata',
            )
            ->from(DiscBackupEntity::class, 'backup')
            ->where('backup.id IN (:ids)')
            ->andWhere('backup.observedPresent = true')
            ->andWhere('backup.probeMetadata IS NOT NULL')
            ->setParameter('ids', array_map(static fn (Uuid $id): string => $id->toString(), $backupIds))
            ->getQuery()
            ->getArrayResult();
        $confirmed = [];
        foreach ($rows as $row) {
            $observed = new DiscBackupObserved(
                self::uuid($row['id']),
                self::uuid($row['library_id']),
                (string) $row['relative_path'],
                $row['kind'] instanceof DiscCandidateKind ? $row['kind'] : DiscCandidateKind::from((string) $row['kind']),
                true,
                LibraryDiscBackupObserved::metadataFromPayload($row['metadata']),
            );
            $confirmed[$observed->backupId->toString()] = $observed;
        }

        return $confirmed;
    }

    public function resolve(DiscBackupObserved $backup): ResolvedDiscBackup
    {
        $library = $this->libraries->findByUuid($backup->libraryId)
            ?? throw new InvalidArgumentException('Disc backup library not found.');
        $root = $library->getPath()->toString();
        $libraryRoot = self::confined($root, $root);
        $backupPath = self::confined($root, rtrim($root, '/') . '/' . $backup->relativePath);
        $present = $backup->kind === DiscCandidateKind::IsoImage ? is_file($backupPath) : is_dir($backupPath);
        if (!$present) {
            throw new InvalidArgumentException('Disc backup not found.');
        }
        $inputPath = $backup->kind === DiscCandidateKind::BlurayFolder
            ? self::confined($root, dirname($backupPath))
            : $backupPath;
        // The verdict may be up to a minute old. FFmpeg opens the members later, confined to the input path,
        // so a member replaced by an escaping link since the walk is refused then.
        $refusal = $this->walks->refusal($backupPath, $backup->kind, $libraryRoot);
        if ($refusal !== null) {
            throw new LibraryMediaFileRefusedException($refusal->reason);
        }

        return new ResolvedDiscBackup($backupPath, $inputPath, $libraryRoot, self::beneath($libraryRoot, $backupPath));
    }

    /**
     * The canonical path below the canonical root. The two are canonicalised in turn, so a link
     * on the root replaced in between can leave the path outside the root.
     */
    private static function beneath(string $root, string $path): string
    {
        if ($path === $root) {
            return '.';
        }
        $prefix = rtrim($root, '/') . '/';
        if (!str_starts_with($path, $prefix)) {
            throw new LibraryMediaFileRefusedException('Disc backup lies outside its library.');
        }

        return substr($path, strlen($prefix));
    }

    private static function uuid(mixed $value): Uuid
    {
        return $value instanceof Uuid ? $value : Uuid::fromString((string) $value);
    }

    private static function confined(string $root, string $path): string
    {
        try {
            return StoragePathBoundary::resolve($root, $path);
        } catch (PathOutsideBaseException $outside) {
            throw new LibraryMediaFileRefusedException('Disc backup lies outside its library.', previous: $outside);
        }
    }
}
