<?php

declare(strict_types=1);

namespace App\Tests\Integration\Library;

use App\Library\Application\DTO\DiscCandidate;
use App\Library\Application\DTO\DiscCandidateKind;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Library\Infrastructure\Doctrine\Repository\DiscBackupObservation;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Integration\OwnershipPersistenceHarness;
use PHPUnit\Framework\TestCase;

final class DiscBackupObservationTest extends TestCase
{
    use OwnershipPersistenceHarness;

    public function testRescanAndReturnKeepTheBackupIdentityAndScopeMissingObservationsToTheirLibrary(): void
    {
        $library = $this->createLibrary();
        $other = $this->createLibrary();
        $candidate = new DiscCandidate('/media/movies/Disc 2.iso', 'Disc 2.iso', DiscCandidateKind::IsoImage);
        $repository = new DiscBackupObservation($this->manager);

        self::assertFalse($repository->hasPresent($library));
        $repository->reconcile($library, [$candidate]);
        $repository->reconcile($other, [$candidate]);
        $original = $this->observations($library);
        self::assertCount(1, $original);
        self::assertSame('Disc 2.iso', $original[0]['relative_path']);
        self::assertSame('iso_image', $original[0]['candidate_kind']);
        self::assertTrue($original[0]['observed_present']);
        self::assertTrue($repository->hasPresent($library));

        $repository->reconcile($library, [$candidate, $candidate]);
        self::assertSame($original, $this->observations($library));

        $repository->reconcile($library, []);
        $missing = $this->observations($library);
        self::assertSame($original[0]['id'], $missing[0]['id']);
        self::assertFalse($missing[0]['observed_present']);
        self::assertFalse($repository->hasPresent($library));
        self::assertTrue($this->observations($other)[0]['observed_present']);

        $repository->reconcile($library, [$candidate]);
        self::assertSame($original, $this->observations($library));
    }

    public function testReplacementUpdatesTheCandidateKindAndAnOuterRollbackRestoresTheObservation(): void
    {
        $library = $this->createLibrary();
        $repository = new DiscBackupObservation($this->manager);
        $repository->reconcile($library, [new DiscCandidate('/media/movies/backup', 'backup', DiscCandidateKind::DvdFolder)]);
        $original = $this->observations($library);
        $connection = $this->manager->getConnection();
        $connection->createSavepoint('disc_replacement');

        $repository->reconcile($library, [new DiscCandidate('/media/movies/backup', 'backup', DiscCandidateKind::BlurayFolder)]);
        $replacement = $this->observations($library);
        self::assertSame($original[0]['id'], $replacement[0]['id']);
        self::assertSame('bluray_folder', $replacement[0]['candidate_kind']);

        $connection->rollbackSavepoint('disc_replacement');
        $this->manager->clear();
        self::assertSame($original, $this->observations($library));

        $repository->reconcile($library, []);
        self::assertFalse($this->observations($library)[0]['observed_present']);
    }

    public function testMappingMatchesMigratedTableAndLibraryDeletionCascades(): void
    {
        $library = $this->createLibrary();
        (new DiscBackupObservation($this->manager))->reconcile($library, [
            new DiscCandidate('/media/movies/VIDEO_TS', 'VIDEO_TS', DiscCandidateKind::DvdFolder),
        ]);
        $this->assertSchemaComparisonIsClean(['library_disc_backups']);
        $this->manager->getConnection()->executeStatement('DELETE FROM libraries WHERE id = ?', [$library->toString()]);
        self::assertSame([], $this->observations($library));
    }

    private function createLibrary(): Uuid
    {
        $library = new LibraryEntity('Movies', 'movies-' . new Uuid(), '/media/movies', 'movie', 'local');
        $this->manager->persist($library);
        $this->manager->flush();

        return $library->getId();
    }

    /** @return list<array{id: string, relative_path: string, candidate_kind: string, observed_present: bool}> */
    private function observations(Uuid $libraryId): array
    {
        return $this->manager->getConnection()->fetchAllAssociative(
            'SELECT id, relative_path, candidate_kind, observed_present FROM library_disc_backups WHERE library_id = ? ORDER BY relative_path COLLATE "C"',
            [$libraryId->toString()],
        );
    }
}
