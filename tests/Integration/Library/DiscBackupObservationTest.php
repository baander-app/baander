<?php

declare(strict_types=1);

namespace App\Tests\Integration\Library;

use App\Library\Application\DTO\DiscCandidate;
use App\Library\Application\DTO\DiscCandidateKind;
use App\Library\Application\Message\DiscBackupObserved;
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

        self::assertSame([], $repository->findKnownPaths($library));
        $repository->reconcile($library, [$candidate]);
        $repository->reconcile($other, [$candidate]);
        $original = $this->observations($library);
        self::assertCount(1, $original);
        self::assertSame('Disc 2.iso', $original[0]['relative_path']);
        self::assertSame('iso_image', $original[0]['candidate_kind']);
        self::assertTrue($original[0]['observed_present']);
        self::assertSame(['Disc 2.iso' => true], $repository->findKnownPaths($library));

        $repository->reconcile($library, [$candidate, $candidate]);
        self::assertSame($original, $this->observations($library));

        $repository->reconcile($library, []);
        $missing = $this->observations($library);
        self::assertSame($original[0]['id'], $missing[0]['id']);
        self::assertFalse($missing[0]['observed_present']);
        self::assertSame(['Disc 2.iso' => false], $repository->findKnownPaths($library));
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
        self::assertSame('jsonb', $this->manager->getConnection()->fetchOne(
            "SELECT data_type FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'library_disc_backups' AND column_name = 'probe_metadata'",
        ));
        $this->manager->getConnection()->executeStatement('DELETE FROM libraries WHERE id = ?', [$library->toString()]);
        self::assertSame([], $this->observations($library));
    }

    public function testConfirmedMetadataIsReplacedAndClearedWhenTheNextScanCannotConfirmIt(): void
    {
        $library = $this->createLibrary();
        $other = $this->createLibrary();
        $candidate = new DiscCandidate('/media/movies/Disc 1.iso', 'Disc 1.iso', DiscCandidateKind::IsoImage);
        $repository = new DiscBackupObservation($this->manager);
        $metadata = $this->metadata();

        $repository->reconcile($library, [$candidate], [$candidate->relativePath => $metadata]);
        $repository->reconcile($other, [$candidate], [$candidate->relativePath => $metadata]);
        $original = $this->observations($library);
        self::assertEquals($metadata, $this->storedMetadata($library));

        $replacement = $metadata;
        $replacement['titles'][0]['duration'] = 1.75;
        $replacement['titles'][0]['chapters'][0]['end'] = 1.75;
        $repository->reconcile($library, [$candidate], [$candidate->relativePath => $replacement]);
        self::assertEquals($replacement, $this->storedMetadata($library));
        self::assertSame($original, $this->observations($library));

        $repository->reconcile($library, [$candidate]);
        self::assertNull($this->storedMetadata($library));
        self::assertSame($original, $this->observations($library));
        self::assertEquals($metadata, $this->storedMetadata($other));
    }

    public function testAnUnchangedRescanLeavesTheObservationRowUnwritten(): void
    {
        $library = $this->createLibrary();
        $candidate = new DiscCandidate('/media/movies/Disc 1.iso', 'Disc 1.iso', DiscCandidateKind::IsoImage);
        $repository = new DiscBackupObservation($this->manager);
        $metadata = $this->metadata();
        $metadata['titles'][0]['entryPoints'] = [['search' => 0.0, 'start' => 0.125]];
        $metadata['titles'][0]['linear'] = true;
        $repository->reconcile($library, [$candidate], [$candidate->relativePath => $metadata]);
        $written = $this->rowVersion($library);

        // The probe lists object keys in another order than jsonb stores them.
        $this->manager->clear();
        $repository->reconcile($library, [$candidate], [$candidate->relativePath => $metadata]);
        self::assertSame($written, $this->rowVersion($library), 'An unchanged rescan writes no row.');

        $metadata['titles'][0]['linear'] = false;
        $repository->reconcile($library, [$candidate], [$candidate->relativePath => $metadata]);
        self::assertNotSame($written, $this->rowVersion($library));
        self::assertEquals($metadata, $this->storedMetadata($library));
    }

    public function testMissingBackupClearsItsMetadataAndRollbackRestoresTheInspectedObservation(): void
    {
        $library = $this->createLibrary();
        $candidate = new DiscCandidate('/media/movies/Disc 1.iso', 'Disc 1.iso', DiscCandidateKind::IsoImage);
        $repository = new DiscBackupObservation($this->manager);
        $metadata = $this->metadata();
        $repository->reconcile($library, [$candidate], [$candidate->relativePath => $metadata]);
        $original = $this->observations($library);
        $connection = $this->manager->getConnection();
        $connection->createSavepoint('disc_metadata');

        $repository->reconcile($library, []);
        self::assertNull($this->storedMetadata($library));
        self::assertFalse($this->observations($library)[0]['observed_present']);

        $connection->rollbackSavepoint('disc_metadata');
        $this->manager->clear();
        self::assertEquals($metadata, $this->storedMetadata($library));
        self::assertSame($original, $this->observations($library));

        $repository->reconcile($library, []);
        $repository->reconcile($library, [$candidate]);
        self::assertNull($this->storedMetadata($library));
        self::assertSame($original, $this->observations($library));
    }

    public function testAKeptBackupRetainsItsPresenceAndMetadataAndIsNotReportedAsObserved(): void
    {
        $library = $this->createLibrary();
        $repository = new DiscBackupObservation($this->manager);
        $kept = new DiscCandidate('/media/movies/drive/Kept.iso', 'drive/Kept.iso', DiscCandidateKind::IsoImage);
        $gone = new DiscCandidate('/media/movies/Gone.iso', 'Gone.iso', DiscCandidateKind::IsoImage);
        $repository->reconcile($library, [$kept, $gone], [$kept->relativePath => $this->metadata()]);
        $before = $this->observations($library);

        $observed = $repository->reconcile($library, [], keptPaths: [$kept->relativePath, 'never-seen.iso']);

        self::assertSame(['Gone.iso'], array_map(static fn (DiscBackupObserved $backup): string => $backup->relativePath, $observed));
        self::assertFalse($observed[0]->present);
        self::assertSame([array_replace($before[0], ['observed_present' => false]), $before[1]], $this->observations($library));
        self::assertEquals($this->metadata(), json_decode((string) $this->manager->getConnection()->fetchOne(
            "SELECT probe_metadata FROM library_disc_backups WHERE library_id = ? AND relative_path = 'drive/Kept.iso'",
            [$library->toString()],
        ), true, flags: JSON_THROW_ON_ERROR));
    }

    /** @return array{format: 'dvd', titles: list<array{key: string, number: int, duration: float, chapters: list<array{number: int, start: float, end: float}>}>} */
    private function metadata(): array
    {
        return [
            'format' => 'dvd',
            'titles' => [[
                'key' => 'dvd:title:1',
                'number' => 1,
                'duration' => 1.25,
                'chapters' => [['number' => 1, 'start' => 0.125, 'end' => 1.25]],
            ]],
        ];
    }

    /** @return array<string, mixed>|null */
    private function storedMetadata(Uuid $libraryId): ?array
    {
        $stored = $this->manager->getConnection()->fetchOne(
            'SELECT probe_metadata FROM library_disc_backups WHERE library_id = ?',
            [$libraryId->toString()],
        );

        return $stored === null ? null : json_decode($stored, true, flags: JSON_THROW_ON_ERROR);
    }

    /** The physical location of the library's observation row, which every UPDATE moves. */
    private function rowVersion(Uuid $libraryId): string
    {
        return (string) $this->manager->getConnection()->fetchOne(
            'SELECT ctid::text FROM library_disc_backups WHERE library_id = ?',
            [$libraryId->toString()],
        );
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
