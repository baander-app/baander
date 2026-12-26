<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Library\Domain\Model\Library;
use App\Library\Domain\Repository\LibraryRepositoryInterface;
use App\Library\Domain\ValueObject\LibraryPath;
use App\Library\Domain\ValueObject\LibrarySlug;
use App\Library\Domain\ValueObject\LibraryType;
use App\Shared\Domain\ValueObject\FilesystemType;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** Deleting a large library outlasts the web server's limit on its queries. */
final class LibraryDeletionTimeTest extends KernelTestCase
{
    public function testALibraryWhoseDeletionOutlastsTheGeneralLimitIsDeleted(): void
    {
        $libraries = self::getContainer()->get(LibraryRepositoryInterface::class);
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);
        $library = Library::create('Large', new LibrarySlug('large-library'), new LibraryPath('/storage/media/large'), LibraryType::Music, FilesystemType::Local);
        $libraries->save($library);
        $connection->executeStatement("CREATE FUNCTION slow_deletion() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN PERFORM pg_sleep(0.6); RETURN OLD; END $$");
        $connection->executeStatement('CREATE TRIGGER slow_deletion BEFORE DELETE ON libraries FOR EACH ROW EXECUTE FUNCTION slow_deletion()');
        $connection->executeStatement("SET LOCAL statement_timeout = '300ms'");

        $libraries->delete($library);

        self::assertNull($libraries->findByUuid($library->getId()));
    }
}
