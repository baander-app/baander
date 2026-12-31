<?php

declare(strict_types=1);

namespace App\Tests\Integration\Books;

use App\Activity\Infrastructure\Doctrine\LoveStore;
use App\Books\Application\Command\AddHighlightCommand;
use App\Books\Application\Command\ChangeMarkCommand;
use App\Books\Application\Command\RemoveMarkCommand;
use App\Books\Application\Command\ReportBookPlaceCommand;
use App\Books\Application\Command\SetBookLoveCommand;
use App\Books\Application\Command\SetBookmarkCommand;
use App\Books\Application\Command\SetBookReadCommand;
use App\Books\Application\CommandHandler\AddHighlightHandler;
use App\Books\Application\CommandHandler\ChangeMarkHandler;
use App\Books\Application\CommandHandler\MemberBookWrite;
use App\Books\Application\CommandHandler\RemoveMarkHandler;
use App\Books\Application\CommandHandler\ReportBookPlaceHandler;
use App\Books\Application\CommandHandler\SetBookLoveHandler;
use App\Books\Application\CommandHandler\SetBookmarkHandler;
use App\Books\Application\CommandHandler\SetBookReadHandler;
use App\Books\Application\Service\MemberReading;
use App\Books\Infrastructure\Doctrine\BookMarkStore;
use App\Books\Infrastructure\Doctrine\BookPositionStore;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Tests\Fixtures\Books\RacesBookWrites;
use App\Tests\Fixtures\Books\ReadableBookFiles;
use App\Tests\Fixtures\Party\PartyCreationRace;
use Closure;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\NativeClock;

/**
 * What members, administrators and imports write about books locks the member, the book, the places and the marks in
 * that order, and the places and marks of one member in the order of their books. Each test makes two of them, or one
 * and an account deletion, meet between two locks of the production code, and both must complete.
 */
final class BookRaceTest extends TestCase
{
    use RacesBookWrites;

    /** @return iterable<string, array{Closure(self, MemberBookWrite, PublicId): mixed}> */
    public static function writesOfAMember(): iterable
    {
        $everything = LibraryReadScope::unrestricted();
        yield 'a place' => [static fn (self $test, MemberBookWrite $write): mixed => new ReportBookPlaceHandler($write, new BookPositionStore($test->reading), ReadableBookFiles::places(), new MemberReading(ReadableBookFiles::places()), new NativeClock())(
            new ReportBookPlaceCommand($test->member['id'], $test->books[0]->getPublicId(), $everything, 1, 6, 1, 9, new DateTimeImmutable()),
        )];
        yield 'a read mark' => [static fn (self $test, MemberBookWrite $write): mixed => new SetBookReadHandler($write, new BookPositionStore($test->reading), new MemberReading(ReadableBookFiles::places()), new NativeClock())(
            new SetBookReadCommand($test->member['id'], $test->books[0]->getPublicId(), $everything, true),
        )];
        yield 'a new bookmark' => [static fn (self $test, MemberBookWrite $write): mixed => new SetBookmarkHandler($write, new BookMarkStore($test->reading), ReadableBookFiles::places(), new NativeClock())(
            new SetBookmarkCommand($test->member['id'], $test->books[0]->getPublicId(), $everything, 1, 9, 'Ny'),
        )];
        yield 'a note' => [static fn (self $test, MemberBookWrite $write): mixed => new SetBookmarkHandler($write, new BookMarkStore($test->reading), ReadableBookFiles::places(), new NativeClock())(
            new SetBookmarkCommand($test->member['id'], $test->books[0]->getPublicId(), $everything, 1, 5, 'Krydsord'),
        )];
        yield 'a highlight' => [static fn (self $test, MemberBookWrite $write): mixed => new AddHighlightHandler($write, new BookMarkStore($test->reading), ReadableBookFiles::places(), new NativeClock())(
            new AddHighlightCommand($test->member['id'], $test->books[0]->getPublicId(), $everything, 1, 0, 9, 'yellow', ''),
        )];
        yield 'the change of a mark' => [static fn (self $test, MemberBookWrite $write, PublicId $mark): mixed => new ChangeMarkHandler($write, new BookMarkStore($test->reading), ReadableBookFiles::places(), new NativeClock())(
            new ChangeMarkCommand($test->member['id'], $mark, $everything, 'Krydsord', null),
        )];
        yield 'the removal of a mark' => [static function (self $test, MemberBookWrite $write, PublicId $mark) use ($everything): void {
            new RemoveMarkHandler($write, new BookMarkStore($test->reading))(new RemoveMarkCommand($test->member['id'], $mark, $everything));
        }];
        yield 'a love' => [static function (self $test, MemberBookWrite $write) use ($everything): void {
            new SetBookLoveHandler($write, new LoveStore($test->reading, new NativeClock()))(new SetBookLoveCommand($test->member['id'], $test->books[0]->getPublicId(), $everything, true));
        }];
    }

    /** @param Closure(self, MemberBookWrite, PublicId): mixed $handle */
    #[DataProvider('writesOfAMember')]
    public function testADeletionWaitsAtTheAccountForAWriteOfItsMember(Closure $handle): void
    {
        $this->storePosition($this->books[0], 5);
        $mark = $this->publicIdOf($this->storeMark($this->books[0], 5));
        $deletion = null;
        $wait = null;
        $write = ReadableBookFiles::memberWrite($this->reading, PartyCreationRace::transaction($this->reading, null), function () use (&$deletion, &$wait): void {
            $deletion = $this->start('delete', $this->member['email']);
            $wait = $this->awaitWait($deletion);
        });

        $handle($this, $write, $mark);

        self::assertNotNull($deletion);
        self::assertSame('users ' . $this->member['id']->toString(), $wait, 'It waits before it holds a place or a mark.');
        self::assertSame(['done' => true], $this->finish($deletion));
        self::assertSame([[], [], []], [$this->rowsOf('book_positions'), $this->rowsOf('book_marks'), $this->observer->fetchAllAssociative('SELECT * FROM book_loves')]);
    }

    public function testADeletionThatMeetsAJoinAtThePlaces(): void
    {
        [$first, $second] = $this->books;
        // A cascade that scans the table reaches the later book first; no plan promises it another order.
        $this->observer->executeStatement('ALTER TABLE book_positions DROP CONSTRAINT book_positions_pkey');
        $staying = $this->user('Ove Sprogøe');
        $this->storePosition($second, 7);
        $this->storePosition($first, 5);
        $this->storePosition($second, 9, $staying['id']);
        $this->gate->beginTransaction();
        $this->gate->executeQuery('SELECT 1 FROM book_positions WHERE user_id = ? AND book_id = ? FOR UPDATE', [$this->member['id']->toString(), $second->getId()->toString()])->free();
        $deletion = $this->start('delete', $this->member['email']);
        self::assertStringStartsWith('book_positions', $this->awaitWait($deletion));
        $join = $this->startJoin($first, $second);
        $this->awaitWait($join);

        $this->gate->rollBack();

        self::assertSame(['done' => true], $this->finish($deletion));
        self::assertSame(['done' => true], $this->finish($join));
        self::assertSame([[$staying['id']->toString(), $first->getId()->toString(), 9]], $this->rowsOf('book_positions'));
    }

    public function testADeletionThatMeetsAJoinAtTheMarks(): void
    {
        [$first, $second] = $this->books;
        $this->scanMarksInTheOrderOfTheirInsertion();
        $staying = $this->user('Ove Sprogøe');
        $held = $this->storeMark($second, 7);
        $this->storeMark($first, 5);
        $this->storeMark($second, 9, $staying['id']);
        $this->hold($held);
        $deletion = $this->start('delete', $this->member['email']);
        self::assertSame("book_marks $held", $this->awaitWait($deletion));
        $join = $this->startJoin($first, $second);
        $this->awaitWait($join);

        $this->gate->rollBack();

        self::assertSame(['done' => true], $this->finish($deletion));
        self::assertSame(['done' => true], $this->finish($join));
        self::assertSame([[$staying['id']->toString(), $first->getId()->toString(), 9]], $this->rowsOf('book_marks'));
    }

    public function testAJoinIntoTheLaterBookThatADeletionMeetsAtThePlaces(): void
    {
        [$first, $second] = $this->books;
        $this->storePosition($first, 5);
        $this->storePosition($second, 7);
        $this->gate->beginTransaction();
        $this->gate->executeQuery('SELECT 1 FROM book_positions WHERE user_id = ? AND book_id = ? FOR UPDATE', [$this->member['id']->toString(), $second->getId()->toString()])->free();
        $join = $this->startJoin($second, $first);
        self::assertStringStartsWith('book_positions', $this->awaitWait($join));
        $deletion = $this->start('delete', $this->member['email']);
        $this->awaitWait($deletion);

        $this->gate->rollBack();

        self::assertSame(['done' => true], $this->finish($join));
        self::assertSame(['done' => true], $this->finish($deletion));
        self::assertSame([], $this->rowsOf('book_positions'));
    }

    public function testADeletionThatMeetsAnImportWhoseFileTakesThePathOfTheLastOne(): void
    {
        [$lost, $kept] = $this->books;
        $this->scanMarksInTheOrderOfTheirInsertion();
        $ids = [Uuid::v7()->toString(), Uuid::v7()->toString()];
        $held = $this->storeMark($lost, 7, id: $ids[1]);
        $this->storeMark($lost, 5, id: $ids[0]);
        $this->hold($held);
        $import = $this->startWrite('take-path', $lost->getLibraryId()->toString(), 'Havnefogeden', '/media/Havnefogeden.epub', '/media/Fyrmesteren.epub');
        self::assertSame("book_marks $held", $this->awaitWait($import));
        $deletion = $this->start('delete', $this->member['email']);
        $this->awaitWait($deletion);

        $this->gate->rollBack();

        self::assertSame(['done' => true], $this->finish($import));
        self::assertSame(['done' => true], $this->finish($deletion));
        self::assertSame([$kept->getId()->toString()], $this->observer->fetchFirstColumn('SELECT id FROM books'));
    }

    public function testAPlaceThatMeetsAJoinMovesWithTheBook(): void
    {
        [$first, $second] = $this->books;
        $this->storePosition($second, 5);
        $join = null;
        $write = ReadableBookFiles::memberWrite($this->reading, PartyCreationRace::transaction($this->reading, null), function () use ($first, $second, &$join): void {
            $join = $this->startJoin($first, $second);
            self::assertStringStartsWith('books', $this->awaitWait($join));
        });

        new ReportBookPlaceHandler($write, new BookPositionStore($this->reading), ReadableBookFiles::places(), new MemberReading(ReadableBookFiles::places()), new NativeClock())(
            new ReportBookPlaceCommand($this->member['id'], $second->getPublicId(), LibraryReadScope::unrestricted(), 1, 6, 1, 9, new DateTimeImmutable()),
        );

        self::assertNotNull($join);
        self::assertSame(['done' => true], $this->finish($join));
        self::assertSame([[$this->member['id']->toString(), $first->getId()->toString(), 6]], $this->rowsOf('book_positions'));
    }

    public function testAChangeThatWaitedForAJoinFindsTheMarkInTheOtherBook(): void
    {
        [$first, $second] = $this->books;
        $mark = $this->storeMark($second, 6, color: 'yellow');
        $this->hold($mark);
        $join = $this->startJoin($first, $second);
        self::assertSame("book_marks $mark", $this->awaitWait($join));
        $change = $this->startWrite('change-mark', $this->member['id']->toString(), $this->publicIdOf($mark)->toString(), 'blue');
        self::assertStringStartsWith('books', $this->awaitWait($change));

        $this->gate->rollBack();

        self::assertSame(['done' => true], $this->finish($join));
        self::assertSame(['done' => true], $this->finish($change));
        self::assertSame([[$first->getId()->toString(), 'blue']], $this->observer->fetchAllNumeric('SELECT book_id, color FROM book_marks'));
    }

    public function testTwoDevicesThatSetOneBookmarkAddOneAndKeepItsNote(): void
    {
        [$book] = $this->books;
        $other = null;
        $write = ReadableBookFiles::memberWrite($this->reading, PartyCreationRace::transaction($this->reading, function () use ($book, &$other): void {
            $other = $this->startWrite('bookmark', $this->member['id']->toString(), $book->getPublicId()->toString(), '6');
            $this->awaitWait($other);
        }));

        new SetBookmarkHandler($write, new BookMarkStore($this->reading), ReadableBookFiles::places(), new NativeClock())(
            new SetBookmarkCommand($this->member['id'], $book->getPublicId(), LibraryReadScope::unrestricted(), 1, 6, 'Krydsord'),
        );

        self::assertNotNull($other);
        self::assertSame(['done' => true], $this->finish($other));
        self::assertSame([['Krydsord', 6]], $this->observer->fetchAllNumeric('SELECT note, char_index FROM book_marks'));
    }

    /** No plan promises a cascade the order of an index, and without the indexes it takes that of the table. */
    private function scanMarksInTheOrderOfTheirInsertion(): void
    {
        $this->observer->executeStatement('DROP INDEX uniq_book_marks_user_id_book_id_numbering_section_char_index, idx_book_marks_user_id_book_id, idx_book_marks_book_id');
    }

    private function hold(string $mark): void
    {
        $this->gate->beginTransaction();
        $this->gate->executeQuery('SELECT 1 FROM book_marks WHERE id = ? FOR UPDATE', [$mark])->free();
    }

    private function publicIdOf(string $mark): PublicId
    {
        return PublicId::fromString($this->observer->fetchOne('SELECT public_id FROM book_marks WHERE id = ?', [$mark]));
    }
}
