<?php

declare(strict_types=1);

namespace App\Tests\Integration\Library;

use App\Library\Domain\Model\Library;
use App\Library\Domain\ValueObject\LibrarySlug;
use App\Library\Domain\ValueObject\LibraryType;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Library\Infrastructure\Doctrine\Repository\LibraryRepository;
use App\Library\Infrastructure\Filesystem\KeptLibraryFolders;
use App\Tests\Fixtures\Library\KeptLibraryFolderRace;
use App\Tests\Fixtures\Library\LibraryScanClaimRace;
use App\Tests\Fixtures\Party\PartyRaceChild;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\Tools\SchemaTool;
use LogicException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/** One process creates a kept library while another deletes the folders of libraries that do not exist. */
final class KeptLibraryFolderRaceTest extends TestCase
{
    private Connection $writer;
    private Connection $observer;
    private LibraryRepository $libraries;
    private KeptLibraryFolders $folders;
    private Library $library;
    private string $schema;
    private string $storage;

    protected function setUp(): void
    {
        if (!getenv('OUTBOX_TEST_DATABASE_URL')) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to a disposable PostgreSQL database.');
        }

        $suffix = bin2hex(random_bytes(8));
        $this->schema = 'kept_library_' . $suffix;
        $this->storage = sys_get_temp_dir() . '/baander-kept-race-' . $suffix;
        $this->observer = LibraryScanClaimRace::connect('public');
        $this->observer->executeStatement('CREATE SCHEMA ' . $this->schema);
        $this->writer = LibraryScanClaimRace::connect($this->schema);
        $manager = LibraryScanClaimRace::entityManager($this->writer);
        new SchemaTool($manager)->createSchema([$manager->getClassMetadata(LibraryEntity::class)]);
        $this->libraries = LibraryScanClaimRace::repository($manager);
        $this->folders = KeptLibraryFolderRace::folders($this->storage);
        $this->library = Library::createKept('Podcasts', new LibrarySlug('podcasts'), $this->folders->root(), LibraryType::Podcast);
    }

    protected function tearDown(): void
    {
        if (isset($this->writer)) {
            while ($this->writer->isTransactionActive()) {
                $this->writer->rollBack();
            }
            $this->writer->close();
        }
        if (isset($this->observer)) {
            $this->observer->executeStatement('DROP SCHEMA IF EXISTS ' . $this->schema . ' CASCADE');
            $this->observer->close();
        }
        if (isset($this->storage)) {
            new Filesystem()->remove($this->storage);
        }
    }

    public function testTheFolderOfALibraryThatIsNotCommittedYetStays(): void
    {
        $this->createUncommitted();
        $cleanUp = $this->cleanUpThatWaits();

        $this->writer->commit();

        self::assertSame(['done' => true], LibraryScanClaimRace::finish($cleanUp, $this->observer));
        self::assertEquals([$this->library->getPublicId()], $this->folders->all());
    }

    public function testTheFolderOfACreationThatIsRolledBackGoes(): void
    {
        $this->createUncommitted();
        $cleanUp = $this->cleanUpThatWaits();

        $this->writer->rollBack();

        self::assertSame(['done' => true], LibraryScanClaimRace::finish($cleanUp, $this->observer));
        self::assertSame([], $this->folders->all());
    }

    public function testTheLockNeedsATransaction(): void
    {
        $this->expectException(LogicException::class);
        $this->libraries->lockKeptFolders();
    }

    private function createUncommitted(): void
    {
        $this->writer->beginTransaction();
        $this->libraries->lockKeptFolders();
        $this->folders->make($this->library->getPublicId());
        $this->libraries->save($this->library);
    }

    /** @return array{process: resource, output: resource, application: string} */
    private function cleanUpThatWaits(): array
    {
        $child = PartyRaceChild::start('../Library/abandoned-library-folders.php', 'kept_library_', $this->schema, $this->storage);
        LibraryScanClaimRace::awaitLockWait($this->observer, $child);

        return $child;
    }
}
