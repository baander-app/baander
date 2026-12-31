<?php

declare(strict_types=1);

namespace App\Books\Application\Service;

use App\Books\Application\Exception\BooksNotFoundException;
use App\Books\Application\Port\BookCatalogReadInterface;
use App\Books\Application\Port\BookFileResolverInterface;
use App\Books\Application\Port\BookTextsInterface;
use App\Books\Application\Port\PassageSearchInterface;
use App\Books\Application\Port\ResolvedBookFile;
use App\Books\Application\Query\MatchingBook;
use App\Books\Application\Query\PlacedFind;
use App\Books\Domain\Service\Finds;
use App\Books\Domain\Service\SearchPassages;
use App\Books\Domain\ValueObject\Find;
use App\Books\Domain\ValueObject\Place;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\SearchResult;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Shared\Domain\ValueObject\SearchedWords;

/**
 * Finds words inside of books. The index says in which passages of all books they stand, and the text of the
 * sections where. Within one book the text is enough.
 *
 * @phpstan-import-type FoundPassage from PassageSearchInterface
 */
final readonly class BookTextSearch
{
    /** In characters. A worker of the web server answers nobody else while PostgreSQL looks for the words. */
    public const int MAX_QUERY_LENGTH = 200;

    public function __construct(
        private PassageSearchInterface $search,
        private BookFileResolverInterface $files,
        private BookTextsInterface $texts,
        private BookCatalogReadInterface $catalog,
    ) {
    }

    /** @return SearchResult the books with the most passages first; its items are {@see MatchingBook} */
    public function inLibraries(SearchOptions $options, LibraryReadScope $scope, Uuid $member): SearchResult
    {
        $words = SearchedWords::in($options->getQuery());
        $found = $this->search->books($words, $options, $scope);
        $ids = array_column($found['books'], 'book');
        $files = $this->files->bestOf($ids);
        $summaries = $this->catalog->summaries($ids, $scope, $member);
        $books = [];
        foreach ($found['books'] as ['book' => $id, 'passages' => $passages, 'best' => $best]) {
            // A book can lose its file between the reads.
            if (!isset($files[$id], $summaries[$id])) {
                continue;
            }
            $finds = [];
            foreach ($this->read($files[$id], $best, $words) as $inPassage) {
                // The first of a passage, so that each of the best passages is shown. Neighbours can share it.
                $first = array_first($inPassage);
                if ($first !== null && !in_array($first->place(), array_map(static fn (Find $find): Place => $find->place(), $finds), false)) {
                    $finds[] = $first;
                }
            }
            $books[] = new MatchingBook($summaries[$id], $passages, self::placed($files[$id], $finds));
        }

        return SearchResult::create($books, $found['total']);
    }

    /**
     * @return SearchResult in the order of the book; its items are {@see PlacedFind}
     *
     * @throws NotFoundException
     */
    public function inBook(PublicId $book, SearchOptions $options, LibraryReadScope $scope): SearchResult
    {
        $file = $this->files->best($book, $scope) ?? throw BooksNotFoundException::book($book);
        $words = SearchedWords::in($options->getQuery());
        $finds = [];
        $seen = [];
        foreach ($words->isEmpty() ? [] : $this->texts->of($file->id) as $number => $section) {
            foreach (SearchPassages::of($section) as $passage) {
                if (!array_all($words->patterns(), static fn (string $pattern): bool => preg_match('/' . $pattern . '/iu', $passage->text) === 1)) {
                    continue;
                }
                foreach (Finds::in($section->slice($passage->start, $passage->end), $number, $passage->start, $words) as $find) {
                    // A passage repeats the end of the one before it, and with it what was found there.
                    $places = array_map(static fn (array $word): string => $number . ':' . $word[0], $find->words);
                    if (array_any($places, static fn (string $place): bool => !isset($seen[$place]))) {
                        $finds[] = $find;
                        $seen += array_fill_keys($places, true);
                    }
                }
            }
        }
        $page = array_slice($finds, $options->getOffset(), $options->getLimit());

        return SearchResult::create(self::placed($file, $page), count($finds));
    }

    /**
     * @param list<FoundPassage> $passages
     *
     * @return iterable<list<Find>> for each passage what stands in it
     */
    private function read(ResolvedBookFile $file, array $passages, SearchedWords $words): iterable
    {
        $bySection = [];
        foreach ($passages as $passage) {
            $bySection[$passage['section']][] = $passage;
        }
        foreach ($bySection as $section => $inSection) {
            $text = $this->texts->of($file->id, [$section])[$section] ?? null;
            foreach ($text === null ? [] : $inSection as ['start' => $start, 'end' => $end]) {
                yield Finds::in($text->slice($start, $end), $section, $start, $words);
            }
        }
    }

    /**
     * @param list<Find> $finds
     *
     * @return list<PlacedFind>
     */
    private static function placed(ResolvedBookFile $file, array $finds): array
    {
        return array_map(static fn (Find $find): PlacedFind => new PlacedFind(
            $find,
            $file->layout->chapterAt($find->place()),
            $file->layout->share($find->place()),
        ), $finds);
    }
}
