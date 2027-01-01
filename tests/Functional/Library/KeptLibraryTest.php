<?php

declare(strict_types=1);

namespace App\Tests\Functional\Library;

use App\Auth\Domain\Model\User;
use App\Library\Application\Port\KeptLibraryInterface;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Library\Domain\Model\Library;
use App\Library\Domain\Repository\LibraryRepositoryInterface;
use App\Library\Domain\ValueObject\LibrarySlug;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Functional\TestCase;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

/** A library of podcasts that the server keeps itself: it makes the folder, never reads it in a scan and deletes it with the library. */
final class KeptLibraryTest extends TestCase
{
    private string $folders;

    protected function setUp(): void
    {
        parent::setUp();
        $storage = static::getContainer()->getParameter('app.storage_path');
        self::assertIsString($storage);
        $this->folders = $storage . '/podcasts';
    }

    protected function tearDown(): void
    {
        $paths = $this->entityManager->getConnection()->fetchFirstColumn('SELECT path FROM libraries WHERE kept');
        parent::tearDown();
        new Filesystem()->remove($paths);
    }

    public function testTheRouteMakesTheFolderAndAMemberLearnsNothingOfIt(): void
    {
        $admin = $this->createAdminUser();
        $member = $this->createTestUser(name: 'Ghita Nørby');

        $created = $this->create($admin, ['sortOrder' => 2]);

        self::assertTrue($created['kept']);
        self::assertSame('podcast', $created['type']);
        self::assertSame(2, $created['sortOrder']);
        self::assertSame($this->folders . '/' . $created['publicId'], $created['path']);
        self::assertDirectoryIsWritable($created['path']);

        static::getContainer()->get(LibraryAccessPortInterface::class)->grant($member->getId(), $this->library($created['slug'])->getId());
        $listed = $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/libraries', $member), 200, 'data')['data'];
        $shown = $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/libraries/' . $created['publicId'], $member), 200, 'data')['data'];
        self::assertSame([$shown], $listed);
        self::assertTrue($shown['kept']);
        self::assertArrayNotHasKey('path', $shown);
        self::assertStringNotContainsString('storage', json_encode($shown, JSON_THROW_ON_ERROR));
    }

    public function testTheConsoleDoesTheSameAsTheRoute(): void
    {
        $fromRoute = $this->create($this->createAdminUser());
        $slug = 'console-' . $fromRoute['slug'];

        $create = $this->command('app:library:create');
        self::assertSame(Command::SUCCESS, $create->execute(['name' => 'Podcasts', 'path' => 'podcast', '--kept' => true, '--slug' => $slug, '--json' => true]), $create->getDisplay());
        $fromConsole = json_decode($create->getDisplay(), true, flags: JSON_THROW_ON_ERROR);

        $own = ['publicId' => true, 'slug' => true, 'path' => true, 'createdAt' => true, 'updatedAt' => true];
        self::assertSame(array_diff_key($fromRoute, $own), array_diff_key($fromConsole, $own));
        self::assertSame($this->folders . '/' . $fromConsole['publicId'], $fromConsole['path']);
        self::assertDirectoryExists($fromConsole['path']);
        self::assertDirectoryExists($fromRoute['path'], 'Another new library leaves the folder of this one.');

        $show = $this->command('app:library:show');
        $show->execute(['library' => $slug]);
        self::assertMatchesRegularExpression('/Kept by Bånder\W+yes/u', $show->getDisplay());
    }

    /** @param array<string, mixed> $content */
    #[DataProvider('refusals')]
    public function testARefusalSaysWhatIsWrongAndMakesNoFolder(array $content, string $message): void
    {
        $before = $this->folderNames();

        $response = $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/libraries', $this->createAdminUser(), $content + ['name' => 'Podcasts', 'kept' => true]), 422);

        self::assertStringContainsString($message, json_encode($response, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        self::assertSame($before, $this->folderNames());
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function refusals(): iterable
    {
        yield 'with a path' => [['path' => '/media/podcasts', 'type' => 'podcast'], 'Bånder makes the folder of a library that it keeps itself. Leave the path out.'];
        yield 'of music' => [['type' => 'music'], 'Bånder can keep only podcasts itself. A library of another type needs the path of its folder.'];
        yield 'of an unknown type' => [['type' => 'vinyl'], 'Invalid library type \"vinyl\"'];
        yield 'an ordinary one without a path' => [['type' => 'podcast', 'kept' => false], 'Path is required.'];
    }

    public function testTheConsoleRefusesAPathAndAMissingType(): void
    {
        $withPath = $this->command('app:library:create');
        self::assertSame(Command::INVALID, $withPath->execute(['name' => 'Podcasts', 'path' => '/media/podcasts', 'type' => 'podcast', '--kept' => true]));
        self::assertStringContainsString('Leave the path out.', self::flat($withPath->getDisplay()));

        $withoutType = $this->command('app:library:create');
        self::assertSame(Command::INVALID, $withoutType->execute(['name' => 'Podcasts', 'path' => 'podcast']));
        self::assertStringContainsString('Give the path of the folder and the type of the library.', self::flat($withoutType->getDisplay()));
    }

    public function testAnOrdinaryLibraryInTheServersOwnFolderIsRefusedAlsoWhenNoLibraryIsKept(): void
    {
        $admin = $this->createAdminUser();

        foreach ([$this->folders . '/harbour-talk', $this->folders, dirname($this->folders)] as $path) {
            $refused = $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/libraries', $admin, ['name' => 'Podcasts', 'path' => $path, 'type' => 'podcast']), 409);
            self::assertSame(['reason' => 'root_reserved'], $refused['error']['details']);
            $create = $this->command('app:library:create');
            self::assertSame(Command::FAILURE, $create->execute(['name' => 'Podcasts', 'path' => $path, 'type' => 'podcast']));
            self::assertStringContainsString($refused['error']['message'], self::flat($create->getDisplay()));
        }
    }

    public function testAScanAsksForNewEpisodesAndFilesNothingFromTheFolder(): void
    {
        $asked = [];
        $kept = $this->createStub(KeptLibraryInterface::class);
        $kept->method('lookForNewTitles')->willReturnCallback(static function (Uuid $libraryId) use (&$asked): void {
            $asked[] = $libraryId->toString();
        });
        static::getContainer()->set(KeptLibraryInterface::class, $kept);
        $admin = $this->createAdminUser();
        $created = $this->create($admin);
        $id = $this->library($created['slug'])->getId()->toString();
        new Filesystem()->dumpFile($created['path'] . '/Harbour Talk/01.mp3', 'an episode that the server fetched');

        $one = $this->command('app:library:scan');
        self::assertSame(Command::SUCCESS, $one->execute(['library' => $created['slug'], '--rescan' => true]), $one->getDisplay());
        self::assertStringContainsString(sprintf('Asked for new episodes of the podcasts in "%s".', $created['slug']), self::flat($one->getDisplay()));
        self::assertSame([$id], $asked);

        $all = $this->command('app:library:scan');
        self::assertSame(Command::SUCCESS, $all->execute(['--all' => true]), $all->getDisplay());
        self::assertSame([$id, $id], $asked);

        $scanned = $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/libraries/' . $created['publicId'], $admin), 200, 'data')['data'];
        self::assertSame('completed', $scanned['scanStatus']);
        self::assertNotNull($scanned['lastScan']);
        self::assertSame(0, $this->entityManager->getConnection()->fetchOne('SELECT count(*) FROM library_file_index WHERE library_id = ?', [$id]));

        // The web queues the scan under the claim it took.
        $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/libraries/' . $created['publicId'] . '/scan', $admin), 202);
        $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/libraries/' . $created['publicId'] . '/scan', $admin), 409);
    }

    public function testADeletionTakesTheFolderAfterItsCommitAndWhatAnEndedProcessLeft(): void
    {
        $admin = $this->createAdminUser();
        $created = $this->create($admin);
        $neighbour = $this->create($admin);
        foreach ([$created, $neighbour] as $library) {
            new Filesystem()->dumpFile($library['path'] . '/Harbour Talk/01.mp3', 'an episode');
        }
        $left = $this->folders . '/' . new PublicId()->toString();
        new Filesystem()->dumpFile($left . '/01.mp3', 'an episode of a library whose deletion did not come this far');
        $connection = $this->entityManager->getConnection();
        $connection->executeStatement("CREATE FUNCTION refuse_deletion() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN RAISE EXCEPTION 'refused'; END \$\$");
        $connection->executeStatement('CREATE TRIGGER refuse_deletion BEFORE DELETE ON libraries FOR EACH ROW EXECUTE FUNCTION refuse_deletion()');

        self::assertSame(500, $this->authenticatedRequest('DELETE', '/api/libraries/' . $created['publicId'], $admin)->getStatusCode());
        self::assertFileExists($created['path'] . '/Harbour Talk/01.mp3', 'A deletion that is rolled back keeps the files.');
        self::assertFileExists($left . '/01.mp3');

        $connection->executeStatement('DROP TRIGGER refuse_deletion ON libraries');
        $this->assertJsonResponse($this->authenticatedRequest('DELETE', '/api/libraries/' . $created['publicId'], $admin), 200);
        self::assertDirectoryDoesNotExist($created['path']);
        self::assertDirectoryDoesNotExist($left);
        self::assertFileExists($neighbour['path'] . '/Harbour Talk/01.mp3');
    }

    public function testTheDatabaseKeepsOnlyPodcasts(): void
    {
        $this->expectExceptionMessage('chk_libraries_kept_type');
        // A nested transaction, so that the one around the test stays usable.
        $this->entityManager->getConnection()->transactional(static fn (Connection $connection) => $connection->executeStatement(
            "INSERT INTO libraries (id, public_id, name, slug, path, type, kept, created_at, updated_at)
             VALUES (gen_random_uuid(), 'keptMusicLibrary00001', 'Music', 'kept-music', '/media/music', 'music', true, now(), now())",
        ));
    }

    /**
     * @param array<string, mixed> $content
     *
     * @return array<string, mixed> the created LibraryResource
     */
    private function create(User $admin, array $content = []): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/libraries', $admin, $content + [
            'name' => 'Podcasts',
            'slug' => 'podcasts-' . bin2hex(random_bytes(4)),
            'type' => 'podcast',
            'kept' => true,
        ]), 201, 'data')['data'];
    }

    private function library(string $slug): Library
    {
        return static::getContainer()->get(LibraryRepositoryInterface::class)->findBySlug(new LibrarySlug($slug))
            ?? throw new \LogicException(sprintf('Library "%s" is missing.', $slug));
    }

    /** @return list<string> */
    private function folderNames(): array
    {
        return is_dir($this->folders) ? (scandir($this->folders) ?: []) : [];
    }

    private function command(string $name): CommandTester
    {
        return new CommandTester(new Application($this->client->getKernel())->find($name));
    }

    /** SymfonyStyle wraps long messages; compare them on one line. */
    private static function flat(string $display): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $display));
    }
}
