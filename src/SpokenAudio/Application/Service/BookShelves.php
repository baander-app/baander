<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Service;

use App\Library\Application\Port\LibraryMediaFilesInterface;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Application\DTO\BookCoverSource;
use App\SpokenAudio\Application\DTO\FiledBooks;
use App\SpokenAudio\Domain\Model\Audiobook;
use App\SpokenAudio\Domain\Model\AudiobookFile;
use App\SpokenAudio\Domain\Repository\AudiobookRepositoryInterface;
use App\SpokenAudio\Domain\Service\BookDescriber;
use App\SpokenAudio\Domain\Service\BookGrouping;
use App\SpokenAudio\Domain\Service\NameReading;
use App\SpokenAudio\Domain\Service\PlayingOrder;
use App\SpokenAudio\Domain\ValueObject\BookFacts;
use App\SpokenAudio\Domain\ValueObject\GroupedBook;
use App\SpokenAudio\Domain\ValueObject\SpokenAudioFile;

/**
 * Sorts the files of folders into books again and stores what changed. A book is known by its files:
 * the group that has most of them keeps it, and the files elsewhere become books of their own. A file
 * that an administrator placed stays in its book, and what is new beside it joins it there. Files that
 * are gone stay in their books without a position, so that they are known when they return. The caller
 * holds the library's lock in an open transaction.
 *
 * @phpstan-type Group array{GroupedBook, non-empty-list<AudiobookFile>}
 */
final readonly class BookShelves
{
    public function __construct(
        private AudiobookRepositoryInterface $books,
        private LibraryMediaFilesInterface $mediaFiles,
        private BookGrouping $grouping,
        private PlayingOrder $playingOrder,
        private BookDescriber $describer,
        private PositionsOfBooks $positions,
    ) {}

    /**
     * @param FilesAtWork<AudiobookFile> $files
     * @param list<string>             $folders     import folders that a file left; those of the files at work are added
     * @param list<string>             $formerBooks IDs of books that lost a file
     * @param array<string, BookFacts> $described   what the files beside the audio say, by folder; where a folder is missing, a book keeps what they said last
     */
    public function arrange(Uuid $libraryId, FilesAtWork $files, array $folders, array $formerBooks = [], array $described = []): FiledBooks
    {
        $books = $this->load($libraryId, $files, $folders, $formerBooks);
        $present = $this->mediaFiles->findAvailableHashesByPaths(
            $libraryId,
            array_map(static fn (AudiobookFile $file): ?string => $file->getPath(), $files->all())
                |> (static fn (array $paths): array => array_filter($paths, is_string(...)))
                |> array_values(...),
        );
        $groups = $this->groups($libraryId, $files->all(), $present);

        $added = $saved = $covers = $filled = [];
        foreach (self::assign($groups, $books, $files, $present) as $key => $parts) {
            $filled[$key] = true;
            $members = array_merge(...$parts);
            $found = array_filter($members, static fn (AudiobookFile $file): bool => isset($present[$file->getPath() ?? ''])) |> array_values(...);
            if ($found === []) {
                continue;
            }
            $playing = $this->inPlayingOrder($parts, $present);
            $first = $playing[0] ?? $found[0];
            $partOfFirst = array_find_key($parts, static fn (array $part): bool => in_array($first, $part, true));
            $group = $groups[$partOfFirst][0];
            $isAlone = $group->folder !== '' && !array_any(
                $groups,
                static fn (array $other, int $index): bool => $index !== $partOfFirst && $other[0]->folder === $group->folder && self::holdsPresentFile($other[1], $present),
            );

            $book = $books[$key] ?? null;
            // Kept also while the book shares its folder, because the import that ends this may not bring the folder.
            $sidecars = $described[$group->folder] ?? $book?->getDescribed() ?? new BookFacts();
            $facts = $this->describer->describe(
                $isAlone ? $sidecars : new BookFacts(),
                array_map(
                    static fn (AudiobookFile $file): object => $file->getContents()->tags,
                    array_filter($playing ?: $found, static fn (AudiobookFile $file): bool => in_array($file, $parts[$partOfFirst], true)) |> array_values(...),
                ),
                $group->name,
                NameReading::fileTitle($first->getRelativePath()),
            );
            $length = array_sum(array_map(static fn (AudiobookFile $file): int => $file->getContents()->length, $playing));
            if ($book === null) {
                $book = Audiobook::create($libraryId, $facts);
                $book->describe($facts, $sidecars, $length);
                $added[] = $book;
            } elseif ($book->describe($facts, $sidecars, $length)) {
                $saved[] = $book;
            }

            self::settle($book, $members, $playing, $files);
            $gotFolderBack = $isAlone && in_array(BookGrouping::importFolder($group->folder), $folders, true);
            if (isset($described[$group->folder]) || $gotFolderBack || array_any($members, $files->isTouched(...))) {
                $covers[] = self::coverSource($book, $isAlone ? $group->folder : null, $playing);
            }
        }
        $emptied = array_diff_key($books, $filled);

        $positions = $this->positions->hold($files);
        array_map($this->books->add(...), $added);
        array_map($this->books->save(...), $saved);
        array_map($this->books->addFile(...), $files->added());
        array_map($this->books->saveFile(...), $files->changed());
        $this->positions->follow($files, $positions);
        array_map($this->books->remove(...), $emptied);

        return new FiledBooks(
            $covers,
            array_map(static fn (Audiobook $book): ?Uuid => $book->getCoverImageId(), $emptied) |> array_filter(...) |> array_values(...),
        );
    }

    /**
     * Completes the files at work until they are all files of their folders and of their books. Books
     * that lie loose above another one are among them, because they are named otherwise beside it.
     *
     * @param FilesAtWork<AudiobookFile> $files
     * @param list<string> $folders
     * @param list<string> $bookIds
     *
     * @return array<string, Audiobook> by ID
     */
    private function load(Uuid $libraryId, FilesAtWork $files, array $folders, array $bookIds): array
    {
        $loadedFolders = $loadedBooks = [];
        while (true) {
            $folders = [...$folders, ...self::importFolders($files->all())]
                |> self::withFoldersAbove(...)
                |> (static fn (array $folders): array => array_diff($folders, $loadedFolders))
                |> array_values(...);
            $files->load($this->books->findFilesInFolders($libraryId, $folders));
            $loadedFolders = [...$loadedFolders, ...$folders];

            $known = array_filter($files->all(), static fn (AudiobookFile $file): bool => !$files->isNew($file));
            $bookIds = [...$bookIds, ...array_map(static fn (AudiobookFile $file): string => $file->getBookId()->toString(), $known)]
                |> array_unique(...)
                |> (static fn (array $ids): array => array_diff($ids, $loadedBooks))
                |> array_values(...);
            if ($folders === [] && $bookIds === []) {
                return $this->books->findByIds($loadedBooks);
            }
            $files->load($this->books->findFilesOfBooks($bookIds));
            $loadedBooks = [...$loadedBooks, ...$bookIds];
            $folders = [];
        }
    }

    /**
     * @param list<AudiobookFile> $files
     *
     * @return list<string>
     */
    private static function importFolders(array $files): array
    {
        return array_map(static fn (AudiobookFile $file): ?string => $file->getImportFolder(), $files)
            |> (static fn (array $folders): array => array_filter($folders, is_string(...)))
            |> array_values(...);
    }

    /**
     * @param list<string> $folders
     *
     * @return array<string> without the library's own folder, unless it is among the given ones
     */
    private static function withFoldersAbove(array $folders): array
    {
        $all = [];
        foreach ($folders as $folder) {
            $all[] = $folder;
            while (($folder = SpokenAudioFile::folderAbove($folder)) !== '') {
                $all[] = $folder;
            }
        }

        return array_unique($all);
    }

    /**
     * @param list<AudiobookFile>   $files
     * @param array<string, string> $present by path
     *
     * @return list<Group> of the files that have a path
     */
    private function groups(Uuid $libraryId, array $files, array $present): array
    {
        $byPath = $gone = [];
        foreach ($files as $file) {
            if ($file->getPath() === null) {
                continue;
            }
            $byPath[$file->getRelativePath()] = $file;
            if (!isset($present[$file->getPath()])) {
                $gone[] = $file->getRelativePath();
            }
        }
        $groups = $this->grouping->group(
            array_map(static fn (AudiobookFile $file): SpokenAudioFile => $file->forGrouping(), $byPath) |> array_values(...),
            $this->books->findFoldersWithBooksBelow($libraryId, self::importFolders($files) |> array_unique(...) |> array_values(...)),
            $gone,
        );

        return array_map(
            static fn (GroupedBook $group): array => [$group, array_map(static fn (SpokenAudioFile $file): AudiobookFile => $byPath[$file->path], $group->files)],
            $groups,
        );
    }

    /**
     * Decides to which book each file belongs.
     *
     * @param FilesAtWork<AudiobookFile> $files
     * @param list<Group>              $groups
     * @param array<string, Audiobook> $books
     * @param array<string, string>    $present by path
     *
     * @return array<string, non-empty-array<int, non-empty-list<AudiobookFile>>> the files of each book by the
     *     index of their group, those without a path behind the last group; the key is the ID of the book, or no
     *     ID for a new one
     */
    private static function assign(array $groups, array $books, FilesAtWork $files, array $present): array
    {
        $keepers = self::keepers($groups, $books, $files, $present);
        $parts = [];
        foreach ($groups as $index => [, $members]) {
            $placed = array_find($members, static fn (AudiobookFile $file): bool => $file->isPlaced());
            if ($placed !== null) {
                // A file belongs to the book of the placed one that it follows.
                $bookId = $placed->getBookId()->toString();
                foreach ($members as $file) {
                    $bookId = $file->isPlaced() ? $file->getBookId()->toString() : $bookId;
                    $parts[$bookId][$index][] = $file;
                }
            } elseif (self::holdsPresentFile($members, $present)) {
                $parts[$keepers[$index] ?? "new {$index}"][$index] = $members;
            } else {
                foreach ($members as $file) {
                    $parts[$file->getBookId()->toString()][$index][] = $file;
                }
            }
        }

        return self::withLostFiles($parts, count($groups), $files);
    }

    /**
     * A file without a path belongs to no group. It stays in its book, or goes where most of the other
     * files of the book went.
     *
     * @param FilesAtWork<AudiobookFile> $files
     * @param array<string, non-empty-array<int, non-empty-list<AudiobookFile>>> $parts
     *
     * @return array<string, non-empty-array<int, non-empty-list<AudiobookFile>>>
     */
    private static function withLostFiles(array $parts, int $index, FilesAtWork $files): array
    {
        $formerBooks = $files->formerOwners();
        $heirs = [];
        foreach ($parts as $book => $ofGroups) {
            foreach (array_merge(...$ofGroups) as $file) {
                $former = $formerBooks[$file->getId()->toString()] ?? null;
                if ($former !== null) {
                    $heirs[$former][$book] = ($heirs[$former][$book] ?? 0) + 1;
                }
            }
        }
        $all = $parts;
        foreach ($files->all() as $file) {
            $book = $file->getBookId()->toString();
            if ($file->getPath() === null) {
                $heir = isset($parts[$book]) || !isset($heirs[$book]) ? $book : (string) array_search(max($heirs[$book]), $heirs[$book], true);
                $all[$heir][$index][] = $file;
            }
        }

        return $all;
    }

    /**
     * The book that each group keeps: of the books that have most of their files in the group, the one
     * with the most of them, and of equals the oldest. Files that are gone count only between equals, so
     * that one new file in place of all others still belongs to their book.
     *
     * @param FilesAtWork<AudiobookFile> $files
     * @param list<Group>              $groups
     * @param array<string, Audiobook> $books
     * @param array<string, string>    $present by path
     *
     * @return array<int, string> book IDs by the index of the group
     */
    private static function keepers(array $groups, array $books, FilesAtWork $files, array $present): array
    {
        $counts = $administered = [];
        foreach ($groups as $index => [, $members]) {
            $isOpen = self::holdsPresentFile($members, $present) && !array_any($members, static fn (AudiobookFile $file): bool => $file->isPlaced());
            foreach ($members as $file) {
                $bookId = $file->getBookId()->toString();
                if ($file->isPlaced()) {
                    $administered[$bookId] = true;
                } elseif ($isOpen && !$files->isNew($file)) {
                    [$there, $all] = $counts[$bookId][$index] ?? [0, 0];
                    $counts[$bookId][$index] = [$there + (int) isset($present[$file->getPath() ?? '']), $all + 1];
                }
            }
        }

        $claims = [];
        foreach (array_diff_key($counts, $administered) as $bookId => $countsOfGroups) {
            $most = max($countsOfGroups);
            $claims[array_search($most, $countsOfGroups, true)][$bookId] = $most;
        }

        return array_map(static function (array $counts) use ($books): string {
            $ids = array_keys($counts);
            usort($ids, static fn (string $a, string $b): int => [$counts[$b], $books[$a]->getCreatedAt(), $a] <=> [$counts[$a], $books[$b]->getCreatedAt(), $b]);

            return $ids[0];
        }, $claims);
    }

    /**
     * @param list<AudiobookFile>   $files
     * @param array<string, string> $present by path
     */
    private static function holdsPresentFile(array $files, array $present): bool
    {
        return array_any($files, static fn (AudiobookFile $file): bool => isset($present[$file->getPath() ?? '']));
    }

    /**
     * The files that play, one group after the other.
     *
     * @param array<int, list<AudiobookFile>> $parts   by the index of the group
     * @param array<string, string>           $present by path
     *
     * @return list<AudiobookFile>
     */
    private function inPlayingOrder(array $parts, array $present): array
    {
        ksort($parts);
        $order = [];
        foreach ($parts as $part) {
            $playing = [];
            foreach ($part as $file) {
                if ($file->getContents()->isReadable() && isset($present[$file->getPath() ?? ''])) {
                    $playing[$file->getRelativePath()] = $file;
                }
            }
            if ($playing !== []) {
                $sorted = array_map(static fn (AudiobookFile $file): SpokenAudioFile => $file->forGrouping(), $playing) |> array_values(...) |> $this->playingOrder->of(...);
                array_push($order, ...array_map(static fn (SpokenAudioFile $file): AudiobookFile => $playing[$file->path], $sorted));
            }
        }

        return $order;
    }

    /**
     * @param FilesAtWork<AudiobookFile> $files
     * @param list<AudiobookFile> $members
     * @param list<AudiobookFile> $playing
     */
    private static function settle(Audiobook $book, array $members, array $playing, FilesAtWork $files): void
    {
        foreach ($members as $file) {
            $index = array_search($file, $playing, true);
            $moved = $file->moveTo($book->getId());
            if ($file->playAt($index === false ? null : $index + 1) || $moved) {
                $files->markChanged($file);
            }
        }
    }

    /** @param list<AudiobookFile> $playing */
    private static function coverSource(Audiobook $book, ?string $folder, array $playing): BookCoverSource
    {
        $first = $playing[0] ?? null;

        return new BookCoverSource(
            $book->getId(),
            $folder === null || $first === null ? null : substr((string) $first->getPath(), 0, -strlen($first->getRelativePath())) . $folder,
            array_filter($playing, static fn (AudiobookFile $file): bool => $file->getContents()->hasCover)
                |> (static fn (array $files): array => array_map(static fn (AudiobookFile $file): string => (string) $file->getPath(), $files))
                |> array_values(...),
        );
    }
}
