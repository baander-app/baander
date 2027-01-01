<?php

declare(strict_types=1);

namespace App\Library\Infrastructure\Doctrine\Repository;

use App\Library\Application\DTO\DiscCandidate;
use App\Library\Application\Message\DiscBackupObserved;
use App\Library\Application\Port\DiscBackupObservationPortInterface;
use App\Library\Infrastructure\Doctrine\Entity\DiscBackupEntity;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Shared\Domain\Model\Uuid;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use InvalidArgumentException;
use LogicException;

final readonly class DiscBackupObservation implements DiscBackupObservationPortInterface
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function findKnownPaths(Uuid $libraryId): array
    {
        $rows = $this->entityManager->getRepository(DiscBackupEntity::class)
            ->createQueryBuilder('backup')
            ->select('backup.relativePath', 'backup.observedPresent')
            ->where('backup.library = :library')
            ->setParameter('library', $libraryId, 'uuid')
            ->getQuery()
            ->getArrayResult();

        return array_column($rows, 'observedPresent', 'relativePath');
    }

    public function reconcile(Uuid $libraryId, array $candidates, array $probeMetadataByPath = [], array $keptPaths = []): array
    {
        if (!$this->entityManager->getConnection()->isTransactionActive()) {
            throw new LogicException('Disc observation reconciliation requires a transaction.');
        }

        // The parent lock serializes absent-row inserts and complete-scan reconciliation. SQL because DQL has no FOR NO KEY
        // UPDATE, which leaves alone whoever writes a row that refers to the library.
        $this->entityManager->getConnection()->executeQuery('SELECT 1 FROM libraries WHERE id = :library FOR NO KEY UPDATE', ['library' => $libraryId->toString()])->free();
        $library = $this->entityManager->find(LibraryEntity::class, $libraryId);
        if ($library === null) {
            throw new InvalidArgumentException('Disc observation library not found.');
        }

        $observations = $this->entityManager->getRepository(DiscBackupEntity::class)
            ->createQueryBuilder('backup')
            ->where('backup.library = :library')
            ->setParameter('library', $libraryId, 'uuid')
            ->orderBy('backup.relativePath', 'ASC')
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();
        $byPath = [];
        foreach ($observations as $observation) {
            $byPath[$observation->getRelativePath()] = $observation;
        }

        usort($candidates, static fn (DiscCandidate $left, DiscCandidate $right): int => strcmp($left->relativePath, $right->relativePath));
        $present = [];
        foreach ($candidates as $candidate) {
            $path = $candidate->relativePath;
            $observation = $byPath[$path] ?? new DiscBackupEntity(new Uuid(), $library, $path, $candidate->kind);
            $observation->observe($candidate->kind, $probeMetadataByPath[$path] ?? null);
            $this->entityManager->persist($observation);
            $byPath[$path] = $observation;
            $present[$path] = true;
        }
        $byPath = array_diff_key($byPath, array_fill_keys($keptPaths, true));
        foreach ($byPath as $path => $observation) {
            if (!isset($present[$path])) {
                $observation->observe(null);
            }
        }
        $this->entityManager->flush();
        ksort($byPath, SORT_STRING);

        return array_map(
            static fn (DiscBackupEntity $observation): DiscBackupObserved => $observation->observed($libraryId),
            array_values($byPath),
        );
    }
}
