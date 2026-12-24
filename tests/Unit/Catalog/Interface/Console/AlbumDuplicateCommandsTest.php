<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Interface\Console;

use App\Catalog\Application\Port\AlbumDuplicatePortInterface;
use App\Catalog\Application\Port\AlbumMergePortInterface;
use App\Catalog\Application\Port\AlbumPortInterface;
use App\Catalog\Application\Query\Album\ListAlbumDuplicatesQuery;
use App\Catalog\Application\QueryHandler\Album\ListAlbumDuplicatesHandler;
use App\Catalog\Domain\Model\Album;
use App\Catalog\Domain\ValueObject\DuplicateGroup;
use App\Catalog\Interface\Console\AlbumDuplicatesCommand;
use App\Catalog\Interface\Console\AlbumMergeCommand;
use App\Catalog\Interface\Resource\AlbumResource;
use App\Catalog\Interface\Resource\DuplicateGroupResource;
use App\Library\Application\Port\LibraryTypeLookupInterface;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Shared\Interface\Console\AdminCommandSupport;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;

final class AlbumDuplicateCommandsTest extends TestCase
{
    private const string LIBRARY = '0199bf3c-8a00-7000-8000-0000000000f6';

    public function testDuplicatesJsonPrintsTheApiPayload(): void
    {
        $groups = [self::group()];
        $duplicates = $this->createMock(AlbumDuplicatePortInterface::class);
        $duplicates->expects(self::once())
            ->method('findDuplicates')
            ->with(self::callback(static fn (Uuid $library): bool => $library->toString() === self::LIBRARY))
            ->willReturn($groups);

        $tester = new CommandTester(new AlbumDuplicatesCommand($this->support($duplicates, $this->libraries())));

        self::assertSame(Command::SUCCESS, $tester->execute(['library' => 'jazz', '--json' => true]));
        self::assertSame(
            json_decode(json_encode(DuplicateGroupResource::collection($groups), JSON_THROW_ON_ERROR), true),
            json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR),
        );
    }

    public function testDuplicatesTableShowsEachAlbumOfEachGroup(): void
    {
        $duplicates = $this->createStub(AlbumDuplicatePortInterface::class);
        $duplicates->method('findDuplicates')->willReturn([self::group()]);

        $tester = new CommandTester(new AlbumDuplicatesCommand($this->support($duplicates, $this->libraries())));

        self::assertSame(Command::SUCCESS, $tester->execute(['library' => 'jazz']));
        $display = $tester->getDisplay();
        self::assertMatchesRegularExpression('/1\s+92%\s+keptAlbumPublicId0001\s+Blue Train\s+1957\s+Blue Note\s+John Coltrane/', $display);
        self::assertMatchesRegularExpression('/mergedAlbumPublicId02\s+Blue Train \(Remaster\)\s+1957\s+-\s+John Coltrane, Lee Morgan/', $display);
    }

    public function testDuplicatesTablePrintsStoredTitlesLiterally(): void
    {
        $albums = [
            Album::create(Uuid::fromString(self::LIBRARY), "<href=https://baander.app>Blue Train</>\033]0;owned\007", 'album'),
            Album::create(Uuid::fromString(self::LIBRARY), 'Blue Train', 'album'),
        ];
        $data = array_map(static fn (Album $album): array => ['coverImage' => null, 'artists' => []] + AlbumResource::from($album), $albums);
        $ids = array_map(static fn (Album $album): Uuid => $album->getId(), $albums);
        $duplicates = $this->createStub(AlbumDuplicatePortInterface::class);
        $duplicates->method('findDuplicates')->willReturn([new DuplicateGroup($ids, 0.92, $data)]);

        $tester = new CommandTester(new AlbumDuplicatesCommand($this->support($duplicates, $this->libraries())));

        self::assertSame(Command::SUCCESS, $tester->execute(['library' => 'jazz'], ['decorated' => true]));
        self::assertStringContainsString('<href=https://baander.app>Blue Train</>', $tester->getDisplay());
        self::assertStringNotContainsString("\033]", $tester->getDisplay(), 'An OSC sequence reached the terminal.');
    }

    public function testDuplicatesReportsALibraryWithoutDuplicates(): void
    {
        $duplicates = $this->createStub(AlbumDuplicatePortInterface::class);
        $duplicates->method('findDuplicates')->willReturn([]);

        $tester = new CommandTester(new AlbumDuplicatesCommand($this->support($duplicates, $this->libraries())));

        self::assertSame(Command::SUCCESS, $tester->execute(['library' => 'jazz']));
        self::assertStringContainsString('No duplicate albums found in the library.', $tester->getDisplay());
    }

    public function testDuplicatesFailsForAnUnknownLibrary(): void
    {
        $duplicates = $this->createMock(AlbumDuplicatePortInterface::class);
        $duplicates->expects(self::never())->method('findDuplicates');
        $libraries = $this->createStub(LibraryTypeLookupInterface::class);
        $libraries->method('resolveId')->willThrowException(new NotFoundException('No library "blues".'));

        $tester = new CommandTester(new AlbumDuplicatesCommand($this->support($duplicates, $libraries)));

        self::assertSame(Command::FAILURE, $tester->execute(['library' => 'blues']));
        self::assertStringContainsString('No library "blues".', $tester->getDisplay());
    }

    public function testMergeMergesTheSourceIntoTheTargetThroughTheMergePort(): void
    {
        $library = Uuid::fromString(self::LIBRARY);
        $target = Album::create($library, 'Blue Train', 'album');
        $source = Album::create($library, 'Blue Train (Remaster)', 'album');
        $merge = $this->createMock(AlbumMergePortInterface::class);
        $merge->expects(self::once())
            ->method('mergeAlbums')
            ->with(
                self::callback(static fn (Uuid $id): bool => $id->equals($target->getId())),
                self::callback(static fn (Uuid $id): bool => $id->equals($source->getId())),
            )
            ->willReturn($target);

        $tester = new CommandTester(new AlbumMergeCommand($this->albums($target, $source), $merge));

        self::assertSame(Command::SUCCESS, $tester->execute([
            'target' => $target->getPublicId()->toString(),
            'source' => $source->getPublicId()->toString(),
            '--force' => true,
        ], ['interactive' => false]));
        self::assertStringContainsString(
            sprintf('Merged "Blue Train (Remaster)" into "Blue Train" (%s).', $target->getPublicId()->toString()),
            preg_replace('/\s+/', ' ', $tester->getDisplay(true)) ?? '',
        );
    }

    public function testMergePromptAndResultPrintStoredTitlesLiterallyWithoutTerminalControls(): void
    {
        $library = Uuid::fromString(self::LIBRARY);
        $target = Album::create($library, 'Blue Train', 'album');
        $source = Album::create($library, "<href=https://baander.app>x</>\033]0;owned\007", 'album');
        $merge = $this->createStub(AlbumMergePortInterface::class);
        $merge->method('mergeAlbums')->willReturn($target);

        $tester = new CommandTester(new AlbumMergeCommand($this->albums($target, $source), $merge));
        $tester->setInputs(['yes']);

        self::assertSame(Command::SUCCESS, $tester->execute([
            'target' => $target->getPublicId()->toString(),
            'source' => $source->getPublicId()->toString(),
        ], ['decorated' => true]));
        $display = $tester->getDisplay(true);
        // Once in the question, once in the result.
        self::assertSame(2, substr_count($display, '<href=https://baander.app>x</>'), $display);
        self::assertStringNotContainsString('\\<', $display);
        self::assertStringNotContainsString("\033]", $display, 'An OSC sequence reached the terminal.');
    }

    public function testMergeJsonPrintsTheMergedAlbumAsTheApiReturnsIt(): void
    {
        $library = Uuid::fromString(self::LIBRARY);
        $target = Album::create($library, 'Blue Train', 'album', year: 1957);
        $source = Album::create($library, 'Blue Train (Remaster)', 'album');
        $merge = $this->createStub(AlbumMergePortInterface::class);
        $merge->method('mergeAlbums')->willReturn($target);

        $tester = new CommandTester(new AlbumMergeCommand($this->albums($target, $source), $merge));

        self::assertSame(Command::SUCCESS, $tester->execute([
            'target' => $target->getPublicId()->toString(),
            'source' => $source->getPublicId()->toString(),
            '--force' => true,
            '--json' => true,
        ], ['interactive' => false]));
        self::assertSame(
            json_decode(json_encode(AlbumResource::from($target), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR),
            json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR),
        );
    }

    public function testMergeWithoutATerminalNeedsForce(): void
    {
        $library = Uuid::fromString(self::LIBRARY);
        $target = Album::create($library, 'Blue Train', 'album');
        $source = Album::create($library, 'Blue Train (Remaster)', 'album');
        $merge = $this->createMock(AlbumMergePortInterface::class);
        $merge->expects(self::never())->method('mergeAlbums');

        $tester = new CommandTester(new AlbumMergeCommand($this->albums($target, $source), $merge));

        self::assertSame(Command::INVALID, $tester->execute([
            'target' => $target->getPublicId()->toString(),
            'source' => $source->getPublicId()->toString(),
        ], ['interactive' => false]));
    }

    public function testMergeFailsForAnUnknownAlbum(): void
    {
        $target = Album::create(Uuid::fromString(self::LIBRARY), 'Blue Train', 'album');
        $merge = $this->createMock(AlbumMergePortInterface::class);
        $merge->expects(self::never())->method('mergeAlbums');

        $tester = new CommandTester(new AlbumMergeCommand($this->albums($target), $merge));

        self::assertSame(Command::FAILURE, $tester->execute([
            'target' => $target->getPublicId()->toString(),
            'source' => (new PublicId())->toString(),
            '--force' => true,
        ]));
        self::assertStringContainsString('Source album not found.', $tester->getDisplay());
    }

    public function testMergeRejectsAnIdThatIsNotAPublicId(): void
    {
        $merge = $this->createMock(AlbumMergePortInterface::class);
        $merge->expects(self::never())->method('mergeAlbums');

        $tester = new CommandTester(new AlbumMergeCommand($this->createStub(AlbumPortInterface::class), $merge));

        self::assertSame(Command::INVALID, $tester->execute([
            'target' => '0199bf3c-8a00-7000-8000-0000000000a1',
            'source' => 'mergedAlbumPublicId02',
            '--force' => true,
        ]));
        self::assertStringContainsString('PublicId must be 21 characters long', $tester->getDisplay());
    }

    public function testMergeRejectedByTheMergeRulesExitsInvalid(): void
    {
        $target = Album::create(Uuid::fromString(self::LIBRARY), 'Blue Train', 'album');
        $source = Album::create(Uuid::v7(), 'Blue Train', 'album');
        $merge = $this->createStub(AlbumMergePortInterface::class);
        $merge->method('mergeAlbums')->willThrowException(new InvalidArgumentException('Albums must be in the same library to merge.'));

        $tester = new CommandTester(new AlbumMergeCommand($this->albums($target, $source), $merge));

        self::assertSame(Command::INVALID, $tester->execute([
            'target' => $target->getPublicId()->toString(),
            'source' => $source->getPublicId()->toString(),
            '--force' => true,
        ]));
        self::assertStringContainsString('Albums must be in the same library to merge.', $tester->getDisplay());
    }

    /** @return iterable<string, array{\RuntimeException}> */
    public static function mergeOutcomes(): iterable
    {
        yield 'an album gone by the time the merge holds its locks' => [new NotFoundException('Source album not found.')];
        yield 'a merge the database ended to break a deadlock' => [new ConflictException(
            'Another change to "Blue Train (Remaster)" or "Blue Train" ran at the same time and nothing was merged. Merge the albums again.',
            ['reason' => 'merge_busy'],
        )];
    }

    /** The API answers these with 404 and 409; the command exits with 1 and prints the same message. */
    #[DataProvider('mergeOutcomes')]
    public function testAMergeTheMergePortRefusesExitsWithOneAndItsMessage(\RuntimeException $outcome): void
    {
        $library = Uuid::fromString(self::LIBRARY);
        $target = Album::create($library, 'Blue Train', 'album');
        $source = Album::create($library, 'Blue Train (Remaster)', 'album');
        $merge = $this->createStub(AlbumMergePortInterface::class);
        $merge->method('mergeAlbums')->willThrowException($outcome);

        $tester = new CommandTester(new AlbumMergeCommand($this->albums($target, $source), $merge));

        self::assertSame(Command::FAILURE, $tester->execute([
            'target' => $target->getPublicId()->toString(),
            'source' => $source->getPublicId()->toString(),
            '--force' => true,
        ]));
        self::assertStringContainsString($outcome->getMessage(), preg_replace('/\s+/', ' ', $tester->getDisplay(true)) ?? '');
    }

    private function albums(Album ...$albums): AlbumPortInterface
    {
        $port = $this->createStub(AlbumPortInterface::class);
        $port->method('findByPublicId')->willReturnCallback(static function (PublicId $publicId) use ($albums): ?Album {
            foreach ($albums as $album) {
                if ($album->getPublicId()->equals($publicId)) {
                    return $album;
                }
            }

            return null;
        });

        return $port;
    }

    private static function group(): DuplicateGroup
    {
        $library = Uuid::fromString(self::LIBRARY);
        $kept = Album::create($library, 'Blue Train', 'album', year: 1957, label: 'Blue Note');
        $merged = Album::create($library, 'Blue Train (Remaster)', 'album', year: 1957);
        $keptData = ['publicId' => 'keptAlbumPublicId0001'] + AlbumResource::from($kept);
        $mergedData = ['publicId' => 'mergedAlbumPublicId02'] + AlbumResource::from($merged);
        $keptData['coverImage'] = null;
        $keptData['artists'] = [['name' => 'John Coltrane', 'role' => null]];
        $mergedData['coverImage'] = null;
        $mergedData['artists'] = [['name' => 'John Coltrane', 'role' => null], ['name' => 'Lee Morgan', 'role' => 'featured']];

        return new DuplicateGroup([$kept->getId(), $merged->getId()], 0.92, [$keptData, $mergedData]);
    }

    /** The lookup by public ID or slug, over every library, that finds the test's library as "jazz". */
    private function libraries(): LibraryTypeLookupInterface
    {
        $libraries = $this->createMock(LibraryTypeLookupInterface::class);
        $libraries->expects(self::once())
            ->method('resolveId')
            ->with('jazz', LibraryReadScope::unrestricted())
            ->willReturn(Uuid::fromString(self::LIBRARY));

        return $libraries;
    }

    private function support(AlbumDuplicatePortInterface $duplicates, LibraryTypeLookupInterface $libraries): AdminCommandSupport
    {
        return new AdminCommandSupport(new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            ListAlbumDuplicatesQuery::class => [new ListAlbumDuplicatesHandler($libraries, $duplicates)],
        ]))]));
    }
}
