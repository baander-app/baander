<?php

declare(strict_types=1);

namespace App\Tests\Unit\Books\Application\Service;

use App\Books\Application\Port\BookCatalogReadInterface;
use App\Books\Application\Port\BookDownloadPermissionInterface;
use App\Books\Application\Port\BookFileResolverInterface;
use App\Books\Application\Port\BookMarkReadInterface;
use App\Books\Application\Port\BookTextsInterface;
use App\Books\Application\Port\ResolvedBookFile;
use App\Books\Application\Port\StoredPositionsInterface;
use App\Books\Application\Query\BookSummary;
use App\Books\Application\Query\MarkInBook;
use App\Books\Application\Query\ReadingProgress;
use App\Books\Application\Service\BookPlaces;
use App\Books\Application\Service\MemberBooks;
use App\Books\Application\Service\MemberReading;
use App\Books\Domain\Model\BookMark;
use App\Books\Domain\ValueObject\Anchor;
use App\Books\Domain\ValueObject\BookCondition;
use App\Books\Domain\ValueObject\BookFacts;
use App\Books\Domain\ValueObject\BookLayout;
use App\Books\Domain\ValueObject\Place;
use App\Books\Domain\ValueObject\Section;
use App\Books\Domain\ValueObject\SectionText;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class MemberBooksTest extends TestCase
{
    private const string TEXT = 'Den første aften kom færgen sent. Fyret blinkede to gange, og så var der stille på øen.';

    public function testTheTextOfABookIsReadOnceForAllMarksInIt(): void
    {
        $texts = $this->createMock(BookTextsInterface::class);
        $texts->expects(self::exactly(2))->method('of')->willReturn([1 => new SectionText('Ny. ' . self::TEXT)]);

        $marks = $this->marks($texts, ['fyr', 34], ['havn', 4], ['fyr', 59], ['gone', 0], ['fyr', 4]);

        self::assertSame(
            [['fyr', 38], ['havn', 8], ['fyr', 63], ['fyr', 8]],
            array_map(static fn (MarkInBook $mark): array => [$mark->book->publicId, $mark->mark->place->character], $marks),
            'In the order in which they were changed.',
        );
    }

    /**
     * @param array{string, int} ...$marks the book and the character of each, in a former text
     *
     * @return list<MarkInBook>
     */
    private function marks(BookTextsInterface $texts, array ...$marks): array
    {
        $stored = $this->createStub(BookMarkReadInterface::class);
        $stored->method('everywhere')->willReturn(['total' => count($marks), 'marks' => array_map(static fn (array $mark): array => [
            'book' => $mark[0],
            'mark' => new BookMark(new PublicId(), Anchor::in(new SectionText(self::TEXT), new Place(1, $mark[1]), 'former'), null, null, new DateTimeImmutable(), new DateTimeImmutable()),
        ], $marks)]);
        $files = $this->createStub(BookFileResolverInterface::class);
        $catalog = $this->createStub(BookCatalogReadInterface::class);
        $files->method('bestOf')->willReturn(array_map(self::file(...), ['fyr' => 'fyr', 'havn' => 'havn']));
        $catalog->method('summaries')->willReturn(array_map(self::summary(...), ['fyr' => 'fyr', 'havn' => 'havn']));
        $places = new BookPlaces($texts);
        $books = new MemberBooks(
            $catalog,
            $files,
            $this->createStub(StoredPositionsInterface::class),
            $stored,
            $this->createStub(BookDownloadPermissionInterface::class),
            new MemberReading($places),
            $places,
        );

        return $books->allMarks(Uuid::v7(), SearchOptions::create(''), LibraryReadScope::unrestricted())->getItems();
    }

    private static function file(string $name): ResolvedBookFile
    {
        $layout = new BookLayout([new Section(4 + mb_strlen(self::TEXT))]);

        return new ResolvedBookFile(Uuid::v7(), Uuid::v7(), "/{$name}.epub", "{$name}.epub", 'hash', 1, 1, 'hash', BookCondition::Readable, $layout, 'numbering', 1);
    }

    private static function summary(string $book): BookSummary
    {
        return new BookSummary($book, 'library', new BookFacts($book), null, BookCondition::Readable, false, new ReadingProgress());
    }
}
