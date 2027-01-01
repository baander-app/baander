<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Library\Application\Command\DeleteLibraryCommand;
use App\Library\Application\CommandHandler\DeleteLibraryHandler;
use App\Library\Application\Service\AbandonedLibraryFolders;
use App\Library\Application\Service\LibraryLookup;
use App\Library\Domain\Model\Library;
use App\Library\Domain\Repository\LibraryRepositoryInterface;
use App\Library\Domain\ValueObject\LibraryPath;
use App\Library\Domain\ValueObject\LibrarySlug;
use App\Library\Domain\ValueObject\LibraryType;
use App\Media\Application\Port\LibraryImagesInterface;
use App\Shared\Application\Port\SleeperInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\ValueObject\FilesystemType;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** A web worker deletes a large library and answers its other requests meanwhile. */
final class LibraryDeletionTest extends KernelTestCase
{
    private LibraryRepositoryInterface $libraries;
    private Connection $connection;

    protected function setUp(): void
    {
        $this->libraries = self::getContainer()->get(LibraryRepositoryInterface::class);
        $this->connection = self::getContainer()->get('doctrine.dbal.default_connection');
    }

    public function testTheAlbumsGoInStepsWithAPauseAfterEach(): void
    {
        $library = $this->library('large');
        $other = $this->library('other');
        $this->albums($library, 60);
        $this->albums($other, 3);
        $left = [];
        $sleeper = $this->createStub(SleeperInterface::class);
        $sleeper->method('sleep')->willReturnCallback(function (float $seconds) use (&$left, $library): void {
            self::assertGreaterThan(0.0, $seconds);
            $left[] = $this->albumsOf($library);
        });
        $images = $this->createStub(LibraryImagesInterface::class);
        $images->method('paths')->willReturn([]);
        $handler = new DeleteLibraryHandler(self::getContainer()->get(LibraryLookup::class), $this->libraries, $images, $sleeper, self::getContainer()->get(TransactionPortInterface::class), self::getContainer()->get(AbandonedLibraryFolders::class));

        $handler(new DeleteLibraryCommand($library->getPublicId()->toString()));

        self::assertSame([35, 10, 0], $left);
        self::assertNull($this->libraries->findByUuid($library->getId()));
        self::assertNotNull($this->libraries->findByUuid($other->getId()));
        self::assertSame(3, $this->albumsOf($other));
    }

    public function testALibraryWhoseDeletionOutlastsTheGeneralLimitIsDeleted(): void
    {
        $library = $this->library('large');
        $this->connection->executeStatement('CREATE FUNCTION slow_deletion() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN PERFORM pg_sleep(0.6); RETURN OLD; END $$');
        $this->connection->executeStatement('CREATE TRIGGER slow_deletion BEFORE DELETE ON libraries FOR EACH ROW EXECUTE FUNCTION slow_deletion()');
        $this->connection->executeStatement("SET LOCAL statement_timeout = '300ms'");

        $this->libraries->delete($library);

        self::assertNull($this->libraries->findByUuid($library->getId()));
    }

    private function library(string $slug): Library
    {
        $library = Library::create($slug, new LibrarySlug($slug), new LibraryPath('/storage/media/' . $slug), LibraryType::Music, FilesystemType::Local);
        $this->libraries->save($library);

        return $library;
    }

    private function albums(Library $library, int $count): void
    {
        $this->connection->executeStatement(
            "INSERT INTO albums (id, public_id, library_id, title, type, created_at, updated_at)
             SELECT gen_random_uuid(), substr(md5(random()::text), 1, 21), :library, 'Album ' || n, 'album', now(), now() FROM generate_series(1, :count::int) n",
            ['library' => $library->getId()->toString(), 'count' => $count],
        );
    }

    private function albumsOf(Library $library): int
    {
        return (int) $this->connection->fetchOne('SELECT count(*) FROM albums WHERE library_id = ?', [$library->getId()->toString()]);
    }
}
