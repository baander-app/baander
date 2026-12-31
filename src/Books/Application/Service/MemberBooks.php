<?php

declare(strict_types=1);

namespace App\Books\Application\Service;

use App\Books\Application\Exception\BooksNotFoundException;
use App\Books\Application\Port\BookCatalogReadInterface;
use App\Books\Application\Port\BookDownloadPermissionInterface;
use App\Books\Application\Port\BookFileResolverInterface;
use App\Books\Application\Port\BookMarkReadInterface;
use App\Books\Application\Port\StoredPosition;
use App\Books\Application\Port\StoredPositionsInterface;
use App\Books\Application\Query\BookDetail;
use App\Books\Application\Query\MarkInBook;
use App\Books\Application\Query\PlacedMark;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\SearchResult;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

/** A book as a member opens it, and the member's own marks. Those in books that the member cannot open are kept and not answered. */
final readonly class MemberBooks
{
    public function __construct(
        private BookCatalogReadInterface $catalog,
        private BookFileResolverInterface $files,
        private StoredPositionsInterface $positions,
        private BookMarkReadInterface $marks,
        private BookDownloadPermissionInterface $downloads,
        private MemberReading $reading,
        private BookPlaces $places,
    ) {
    }

    /** @throws NotFoundException */
    public function book(PublicId $book, LibraryReadScope $scope, Uuid $member): BookDetail
    {
        $file = $this->files->best($book, $scope);
        $summary = $this->catalog->summaries([$book->toString()], $scope, $member)[$book->toString()] ?? null;
        if ($file === null || $summary === null) {
            throw BooksNotFoundException::book($book);
        }

        return new BookDetail(
            $summary,
            $file->layout,
            $file->revision(),
            $this->reading->state($this->positions->of($book, $member) ?? new StoredPosition(), $file),
            $this->downloads->allows($member),
        );
    }

    /**
     * @return list<PlacedMark> in the order of the book, then the oldest first
     *
     * @throws NotFoundException
     */
    public function marks(PublicId $book, LibraryReadScope $scope, Uuid $member): array
    {
        $file = $this->files->best($book, $scope) ?? throw BooksNotFoundException::book($book);
        $marks = $this->places->marks($file, $this->marks->inBook($book, $member));
        usort($marks, static fn (PlacedMark $one, PlacedMark $other): int => [$one->place->section, $one->place->character] <=> [$other->place->section, $other->place->character]);

        return $marks;
    }

    /** @return SearchResult the last changed first; its items are {@see MarkInBook} */
    public function allMarks(Uuid $member, SearchOptions $options, LibraryReadScope $scope): SearchResult
    {
        $found = $this->marks->everywhere($member, $options, $scope);
        $ids = array_column($found['marks'], 'book') |> array_unique(...) |> array_values(...);
        $files = $this->files->bestOf($ids);
        $books = $this->catalog->summaries($ids, $scope, $member);
        $marks = [];
        foreach ($ids as $book) {
            // A book can lose its file between the reads.
            if (isset($files[$book], $books[$book])) {
                // All marks of a book at once, because each call can read its whole text.
                $inBook = array_filter($found['marks'], static fn (array $mark): bool => $mark['book'] === $book);
                foreach (array_combine(array_keys($inBook), $this->places->marks($files[$book], array_column($inBook, 'mark'))) as $order => $mark) {
                    $marks[$order] = new MarkInBook($mark, $books[$book]);
                }
            }
        }
        ksort($marks);

        return SearchResult::create(array_values($marks), $found['total']);
    }
}
