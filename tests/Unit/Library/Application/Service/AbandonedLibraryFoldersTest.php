<?php

declare(strict_types=1);

namespace App\Tests\Unit\Library\Application\Service;

use App\Library\Application\Service\AbandonedLibraryFolders;
use App\Library\Domain\Model\Library;
use App\Library\Domain\Repository\LibraryRepositoryInterface;
use App\Library\Domain\ValueObject\LibrarySlug;
use App\Library\Domain\ValueObject\LibraryType;
use App\Shared\Domain\Model\PublicId;
use App\Tests\Fixtures\Catalog\PassThroughTransaction;
use App\Tests\Fixtures\Library\InMemoryKeptLibraryFolders;
use App\Tests\Fixtures\Library\InMemoryLibraryRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Clock\MockClock;

final class AbandonedLibraryFoldersTest extends TestCase
{
    private InMemoryLibraryRepository $libraries;
    private InMemoryKeptLibraryFolders $folders;
    private Library $library;

    protected function setUp(): void
    {
        $this->libraries = new InMemoryLibraryRepository(new MockClock());
        $this->folders = new InMemoryKeptLibraryFolders();
        $this->library = $this->libraries->add(Library::createKept('Podcasts', new LibrarySlug('podcasts'), $this->folders->root(), LibraryType::Podcast));
        $this->folders->make($this->library->getPublicId());
    }

    public function testOnlyFoldersWithoutALibraryGo(): void
    {
        $this->folders->make(new PublicId());
        $this->folders->make(new PublicId());

        $this->abandoned(new NullLogger())->delete();

        self::assertEquals([$this->library->getPublicId()], $this->folders->all());
        self::assertSame(['locked kept folders'], $this->libraries->log);
    }

    public function testAFolderThatCannotBeDeletedIsLoggedAndTheOthersGo(): void
    {
        $stuck = new PublicId();
        $this->folders->stuck[$stuck->toString()] = true;
        $this->folders->make($stuck);
        $this->folders->make(new PublicId());
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(
            self::stringContains('stays in the storage'),
            self::callback(static fn (array $context): bool => str_contains($context['error'], $stuck->toString())),
        );

        $this->abandoned($logger)->delete();

        self::assertEquals([$this->library->getPublicId(), $stuck], $this->folders->all());
    }

    public function testAFailedReadOfTheLibrariesDeletesNothingAndIsLogged(): void
    {
        $this->folders->make(new PublicId());
        $libraries = $this->createStub(LibraryRepositoryInterface::class);
        $libraries->method('findAllOrdered')->willThrowException(new RuntimeException('The database is gone.'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');

        new AbandonedLibraryFolders($libraries, $this->folders, new PassThroughTransaction(), $logger)->delete();

        self::assertCount(2, $this->folders->all());
    }

    private function abandoned(LoggerInterface $logger): AbandonedLibraryFolders
    {
        return new AbandonedLibraryFolders($this->libraries, $this->folders, new PassThroughTransaction(), $logger);
    }
}
