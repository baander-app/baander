<?php

declare(strict_types=1);

namespace App\Tests\Unit\Library\Application;

use App\Library\Application\SpokenAudioScanner;
use App\Library\Application\BookScanner;
use App\Library\Application\Port\OutdatedBookFilesInterface;
use App\Library\Application\Port\SpokenAudioFoldersInterface;
use App\Tests\Fixtures\Catalog\PassThroughTransaction;
use App\Library\Application\CommandHandler\CreateLibraryHandler;
use App\Library\Application\Exception\LibraryBusyException;
use App\Library\Application\LibraryDiscovery;
use App\Library\Application\LibraryProvisioner;
use App\Library\Application\MovieScanner;
use App\Library\Application\Port\DiscBackupObservationPortInterface;
use App\Transcode\Application\Port\DiscProbePortInterface;
use App\Library\Application\PublicationScanner;
use App\Library\Application\TvScanner;
use App\Library\Application\MusicScanner;
use App\Library\Application\Port\DirectoryScannerPortInterface;
use App\Library\Application\Port\KeptLibraryInterface;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Library\Application\Service\AbandonedLibraryFolders;
use App\Library\Application\Service\LibraryLookup;
use App\Library\Application\Service\LibraryScanClaims;
use App\Library\Domain\Model\Library;
use App\Library\Domain\Repository\LibraryFileIndexRepositoryInterface;
use App\Library\Domain\Repository\LibraryRepositoryInterface;
use App\Library\Domain\ValueObject\LibrarySlug;
use App\Library\Domain\ValueObject\LibraryType;
use App\Library\Application\DTO\MediaFile;
use App\Library\Application\DTO\DiscCandidate;
use App\Library\Application\DTO\DiscCandidateKind;
use App\Library\Application\DTO\DirectoryScan;
use App\Library\Application\DTO\FolderState;
use App\Shared\Domain\ValueObject\FilesystemType;
use App\Tests\Fixtures\Library\InMemoryKeptLibraryFolders;
use App\Tests\Fixtures\Library\InMemoryLibraryRepository;
use App\Tests\Fixtures\Messaging\CancelAtCheckpoint;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Filesystem\Filesystem;

final class LibraryProvisionerTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-provisioning-' . bin2hex(random_bytes(8));
        (new Filesystem())->dumpFile($this->directory . '/Fixture Movie/clip.mp4', 'fixture video bytes');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    public function testCreatesLocalMovieLibraryBeforeScanning(): void
    {
        $libraries = $this->createMock(LibraryRepositoryInterface::class);
        $libraries->method('findBySlug')->willReturn(null);
        $libraries->expects($this->once())->method('save')->willReturnCallback(function (Library $library): void {
            $this->assertSame(FilesystemType::Local, $library->getFilesystemType());
            $this->assertSame(LibraryType::Movie, $library->getType());
            $this->assertSame('Movie fixture', $library->getName());
            $this->assertSame('/tmp/baander-video-fixture', $library->getPath()->toString());
            throw new \RuntimeException('Creation observed before scan');
        });
        $directoryScanner = $this->createMock(DirectoryScannerPortInterface::class);
        $directoryScanner->expects($this->never())->method('scanSources');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Creation observed before scan');
        $this->provisioner($libraries, $directoryScanner)
            ->provisionMovieLibrary('Movie fixture', 'movie-fixture', '/tmp/baander-video-fixture');
    }

    public function testSecondProvisionReusesTheLibraryAndReturnsDiscoveredDirectories(): void
    {
        $libraries = new InMemoryLibraryRepository(new MockClock());
        $provisioner = $this->provisioner($libraries, $this->directoryScanner());

        $first = $provisioner->provisionMovieLibrary('E2E Test Movies', 'e2e-test-movies', $this->directory);
        $second = $provisioner->provisionMovieLibrary('E2E Test Movies', 'e2e-test-movies', $this->directory);

        self::assertTrue($first->created);
        self::assertFalse($second->created);
        self::assertTrue($first->libraryId->equals($second->libraryId));
        self::assertCount(1, $libraries->findAllOrdered(), 'The second run must not create another library.');
        self::assertSame('E2E Test Movies', $second->libraryName);
        self::assertCount(1, $second->discoveries);
        $discovery = $second->discoveries[0];
        self::assertTrue($discovery->libraryId->equals($second->libraryId));
        self::assertSame('movie', $discovery->libraryType);
        self::assertSame($this->directory . '/Fixture Movie', $discovery->directory);
        self::assertCount(1, $discovery->files);
        self::assertSame(hash_file('xxh3', $this->directory . '/Fixture Movie/clip.mp4'), $discovery->files[0]->hash);
        // Each provisioning scan ran under its own claim and ended it.
        self::assertSame(['claimed e2e-test-movies', 'completed e2e-test-movies', 'claimed e2e-test-movies', 'completed e2e-test-movies'], $libraries->log);
        self::assertSame('completed', $libraries->findAllOrdered()[0]->getDiscoveryStatus());
    }

    public function testProvisioningALibraryAnotherScanHoldsIsAConflict(): void
    {
        $clock = new MockClock();
        $libraries = new InMemoryLibraryRepository($clock);
        $provisioner = $this->provisioner($libraries, $this->directoryScanner());
        $provisioner->provisionMovieLibrary('E2E Test Movies', 'e2e-test-movies', $this->directory);
        (new LibraryScanClaims(new LibraryLookup($libraries), $libraries, $clock))->claim('e2e-test-movies');

        $this->expectException(LibraryBusyException::class);
        $provisioner->scanExistingLibrary('e2e-test-movies');
    }

    public function testScanningAMissingExistingLibraryReturnsNullWithoutScanning(): void
    {
        $libraries = $this->createStub(LibraryRepositoryInterface::class);
        $libraries->method('findBySlug')->willReturn(null);
        $directoryScanner = $this->createMock(DirectoryScannerPortInterface::class);
        $directoryScanner->expects($this->never())->method('scanSources');

        self::assertNull($this->provisioner($libraries, $directoryScanner)->scanExistingLibrary('e2e-test-movies'));
    }

    public function testALibraryThatTheServerKeepsHasNoFilmsToScan(): void
    {
        $libraries = new InMemoryLibraryRepository(new MockClock());
        $folders = new InMemoryKeptLibraryFolders();
        $libraries->add(Library::createKept('Podcasts', new LibrarySlug('podcasts'), $folders->root(), LibraryType::Podcast));
        $directoryScanner = $this->createMock(DirectoryScannerPortInterface::class);
        $directoryScanner->expects($this->never())->method(self::anything());

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Bånder keeps the library "podcasts" itself');
        $this->provisioner($libraries, $directoryScanner)->scanExistingLibrary('podcasts');
    }

    private function provisioner(LibraryRepositoryInterface $libraries, DirectoryScannerPortInterface $directoryScanner): LibraryProvisioner
    {
        $fileIndex = $this->createStub(LibraryFileIndexRepositoryInterface::class);
        $logger = new NullLogger();
        $movieScanner = new MovieScanner(
            $directoryScanner,
            $fileIndex,
            $logger,
            new CancelAtCheckpoint(),
            new PassThroughTransaction(),
            $this->createStub(DiscBackupObservationPortInterface::class),
            $this->createStub(DiscProbePortInterface::class),
        );
        $events = $this->createStub(EventDispatcherInterface::class);
        $events->method('dispatch')->willReturnArgument(0);
        $folders = new InMemoryKeptLibraryFolders();

        return new LibraryProvisioner(
            $libraries,
            new CreateLibraryHandler(
                $libraries,
                $this->createStub(LibraryAccessPortInterface::class),
                new PassThroughTransaction(),
                $folders,
                new AbandonedLibraryFolders($libraries, $folders, new PassThroughTransaction(), $logger),
            ),
            new LibraryScanClaims(new LibraryLookup($libraries), $libraries, new MockClock()),
            new LibraryDiscovery(
                new MusicScanner($directoryScanner, $fileIndex, $logger, new CancelAtCheckpoint(), new PassThroughTransaction()),
                $movieScanner,
                new TvScanner($movieScanner),
                new PublicationScanner($directoryScanner, $fileIndex, $logger, new CancelAtCheckpoint(), new PassThroughTransaction()),
                new SpokenAudioScanner($directoryScanner, $fileIndex, $this->createStub(SpokenAudioFoldersInterface::class), $logger, new CancelAtCheckpoint(), new PassThroughTransaction()),
                new BookScanner($directoryScanner, $fileIndex, $this->createStub(OutdatedBookFilesInterface::class), $logger, new CancelAtCheckpoint(), new PassThroughTransaction()),
                $events,
                $logger,
                $this->createStub(KeptLibraryInterface::class),
            ),
            $movieScanner,
        );
    }

    private function directoryScanner(): DirectoryScannerPortInterface
    {
        $path = $this->directory . '/Fixture Movie/clip.mp4';
        $scanner = $this->createStub(DirectoryScannerPortInterface::class);
        $scanner->method('scanSources')->willReturn(new DirectoryScan($this->directory, FolderState::Listed, [
            new MediaFile($path, 'Fixture Movie/clip.mp4', 'mp4', (int) filesize($path), (int) filemtime($path)),
            new DiscCandidate($this->directory . '/Fixture Movie/disc.iso', 'Fixture Movie/disc.iso', DiscCandidateKind::IsoImage),
        ]));

        return $scanner;
    }
}
