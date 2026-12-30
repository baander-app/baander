<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\Service;

use App\SpokenAudio\Domain\ValueObject\BookName;
use App\SpokenAudio\Domain\ValueObject\GroupedBook;
use App\SpokenAudio\Domain\ValueObject\SpokenAudioFile;

/**
 * Decides which audio files are one book.
 *
 * In a folder the album tags decide. Files without one are a book when their names differ only in the
 * number of a track, part or chapter, or when their names begin with the numbers of chapters, whatever
 * title follows each number. A subfolder that is named as a disc, part or chapter belongs to
 * the book of the folder above it, whatever its tags say. One that is named by a number alone belongs
 * there when its album tag is also that of a numbered folder beside it, or when at least two of them
 * have no album tag at all.
 */
final readonly class BookGrouping
{
    /** Text may follow the number of a disc at once; a part or chapter number may begin a title, as in "Chapter 11 Harbour". */
    private const string PART_FOLDER = '~^(?:'
        . '(?:' . NameReading::DISC . ')[\s.#-]*\d{1,3}(?![\p{L}\p{N}])'
        . '|(?:(?:' . NameReading::PART . '|' . NameReading::CHAPTER . ')[\s.#-]*\d{1,3}'
        . '|\d{1,3}[\s.]*(?:' . NameReading::DISC . '|' . NameReading::PART . '|' . NameReading::CHAPTER . '))'
        . '(?=$|\s*[-–—:,.(\[]|\s+(?:of|von|af|av)\s+\d)'
        . ')~iuD';

    private const string NUMBERED_FOLDER = '~^\d{1,3}$~D';

    /** The number of a track, part or chapter, a range such as 01-02 included, but not that of a volume or an episode, nor a year. */
    private const string PART_NUMBER = '~(?:(?<!\p{L})(?:' . NameReading::VOLUME . '|' . NameReading::EPISODE . '|' . NameReading::SEASON . ')[\s.#-]*\d+'
        . '|(?<!\d)' . NameReading::YEAR . ')(*SKIP)(*FAIL)'
        . '|(?<!\d)\d{1,4}(?:(?:[-–&+]|\s*(?:of|von|af|av)\s*)\d{1,4})*(?!\d)~iu';

    private const string LEADING_NUMBER = '~^(?!' . NameReading::YEAR . ')\d{1,4}(?![\p{L}\p{N}])~u';

    private const string WORD_BEFORE_NUMBER = '~(?<!\p{L})(?:' . NameReading::DISC . '|' . NameReading::PART . '|' . NameReading::CHAPTER . '|' . NameReading::TRACK . ')$~iuD';

    public function __construct(
        private BookNameParser $nameParser = new BookNameParser(),
        private PlayingOrder $playingOrder = new PlayingOrder(),
    ) {}

    /**
     * The folder whose files have to be grouped together with those of this one: the closest that is
     * named neither as a part nor by a number alone, because only the tags of all of its files decide
     * whether a numbered folder is a part of the book above it.
     */
    public static function importFolder(string $folder): string
    {
        while ($folder !== '') {
            $name = NameReading::lastFolder($folder);
            if (preg_match(self::PART_FOLDER, $name) !== 1 && preg_match(self::NUMBERED_FOLDER, $name) !== 1) {
                break;
            }
            $folder = SpokenAudioFile::folderAbove($folder);
        }

        return $folder;
    }

    /** Whether the album tags of two files name two books. A file without one says nothing. */
    public static function haveOtherAlbums(SpokenAudioFile $one, SpokenAudioFile $other): bool
    {
        $albums = array_filter([self::album($one), self::album($other)], is_string(...));

        return count(array_unique($albums)) > 1;
    }

    /**
     * @param list<SpokenAudioFile> $files            every audio file of the folders in question: a file that is
     *                                                missing here can change which of the others are one book
     * @param list<string>          $foldersWithBooks folders that hold other books somewhere below them
     * @param list<string>          $gone             the paths of files that are not there any more. They tell which
     *                                                files are one book, but name none and share no folder
     *
     * @return list<GroupedBook> in the order of their folders and names
     */
    public function group(array $files, array $foldersWithBooks = [], array $gone = []): array
    {
        $isGone = array_fill_keys($gone, true);
        $there = static fn (array $files): array => array_filter($files, static fn (SpokenAudioFile $file): bool => !isset($isGone[$file->path])) |> array_values(...);
        $bookFolders = self::bookFolders($files);
        $foldersWithBooksBelow = array_fill_keys($foldersWithBooks, true);
        foreach ($there($files) as $file) {
            $folder = $bookFolders[$file->folder()];
            while ($folder !== '') {
                $folder = SpokenAudioFile::folderAbove($folder);
                $foldersWithBooksBelow[$folder] = true;
            }
        }

        $loose = $inParts = [];
        foreach ($files as $file) {
            $folder = $bookFolders[$file->folder()];
            if ($folder === $file->folder()) {
                $loose[$folder][] = $file;
            } else {
                $inParts[$folder][] = $file;
            }
        }

        $books = [];
        foreach (array_unique($bookFolders) as $folder) {
            $groups = self::groupsOfFolder($loose[$folder] ?? []);
            $parts = $inParts[$folder] ?? [];
            if ($parts !== []) {
                $above = self::groupAboveParts($groups, $parts);
                if ($above !== null) {
                    $parts = [...$groups[$above], ...$parts];
                    unset($groups[$above]);
                }
                $books[] = $this->book($folder, $this->nameOfFolder($folder, $there($parts) ?: $parts), $parts);
            }

            $groupsThere = array_filter($groups, static fn (array $group): bool => $there($group) !== []);
            $shared = $folder === '' || $there($parts) !== [] || count($groupsThere) > 1 || isset($foldersWithBooksBelow[$folder]);
            foreach ($groups as $group) {
                $books[] = $this->book($folder, $this->nameOfGroup($folder, $there($group) ?: $group, $shared), $group);
            }
        }

        $keys = array_map(
            static fn (GroupedBook $book): string => NameReading::sortKey("{$book->folder}/") . "\0" . NameReading::sortKey($book->files[0]->path),
            $books,
        );
        array_multisort($keys, SORT_STRING, $books);

        return $books;
    }

    /**
     * The book folder of each folder that holds files.
     *
     * @param list<SpokenAudioFile> $files
     *
     * @return array<array-key, string>
     */
    private static function bookFolders(array $files): array
    {
        $albums = [];
        foreach ($files as $file) {
            $album = self::album($file);
            $folder = $file->folder();
            while ($folder !== '') {
                $albums[$folder] ??= [];
                if ($album !== null) {
                    $albums[$folder][$album] = true;
                }
                $folder = SpokenAudioFile::folderAbove($folder);
            }
        }

        $partFolders = $numbered = [];
        foreach ($albums as $folder => $albumsOfFolder) {
            $name = NameReading::lastFolder((string) $folder);
            if (preg_match(self::PART_FOLDER, $name) === 1) {
                $partFolders[$folder] = $albumsOfFolder;
            } elseif (preg_match(self::NUMBERED_FOLDER, $name) === 1) {
                $numbered[SpokenAudioFile::folderAbove((string) $folder)][$folder] = $albumsOfFolder;
            }
        }
        foreach ($numbered as $siblings) {
            $partFolders += self::numberedParts($siblings);
        }

        $bookFolders = [];
        foreach ($files as $file) {
            $folder = $file->folder();
            while (isset($partFolders[$folder])) {
                $folder = SpokenAudioFile::folderAbove($folder);
            }
            $bookFolders[$file->folder()] = $folder;
        }

        return $bookFolders;
    }

    /**
     * @param non-empty-array<array-key, array<array-key, true>> $siblings the album tags of each numbered folder of one folder
     *
     * @return array<array-key, array<array-key, true>> those of them that belong to the book above
     */
    private static function numberedParts(array $siblings): array
    {
        $holders = [];
        foreach ($siblings as $albums) {
            foreach (array_keys($albums) as $album) {
                $holders[$album] = ($holders[$album] ?? 0) + 1;
            }
        }
        if ($holders === []) {
            return count($siblings) > 1 ? $siblings : [];
        }

        return array_filter(
            $siblings,
            static fn (array $albums): bool => array_any($albums, static fn (bool $has, int|string $album): bool => $holders[$album] > 1),
        );
    }

    /**
     * @param list<SpokenAudioFile> $files the files that lie in one folder
     *
     * @return list<non-empty-list<SpokenAudioFile>>
     */
    private static function groupsOfFolder(array $files): array
    {
        $albumsOfPattern = [];
        foreach ($files as $file) {
            $album = self::album($file);
            if ($album !== null) {
                $albumsOfPattern[self::namePattern($file)][$album] = $album;
            }
        }

        $groups = $untagged = [];
        foreach ($files as $file) {
            // A file that lacks the tag goes with the one album whose files are named like it.
            $albums = $albumsOfPattern[self::namePattern($file)] ?? [];
            $album = self::album($file) ?? (count($albums) === 1 ? array_first($albums) : null);
            if ($album !== null) {
                $groups["album {$album}"][] = $file;
            } else {
                $untagged[] = $file;
            }
        }

        $chapters = self::numberedChapters($untagged);
        foreach ($untagged as $index => $file) {
            $groups[isset($chapters[$index]) ? 'chapters' : 'name ' . self::namePattern($file)][] = $file;
        }

        $recordings = array_map(self::recordings(...), array_values($groups));

        return array_merge(...$recordings);
    }

    /**
     * The files whose names begin with a number, when these numbers count from 0 or 1 and none stands
     * twice; a missing one is a missing chapter. An M4B file holds a whole audiobook, so its number is
     * the place in a series.
     *
     * @param list<SpokenAudioFile> $files
     *
     * @return array<int, SpokenAudioFile> with the keys that the files had
     */
    private static function numberedChapters(array $files): array
    {
        $numbers = [];
        foreach ($files as $index => $file) {
            if (strtolower($file->extension()) !== 'm4b' && preg_match(self::LEADING_NUMBER, NameReading::readable($file->stem()), $match) === 1) {
                $numbers[$index] = (int) $match[0];
            }
        }

        return $numbers !== [] && min($numbers) <= 1 && count(array_unique($numbers)) === count($numbers)
            ? array_intersect_key($files, $numbers)
            : [];
    }

    /**
     * Separates two recordings of one title. The files of each narrator then begin at the same number,
     * while narrators who share a book read different chapters of it.
     *
     * @param non-empty-list<SpokenAudioFile> $files
     *
     * @return list<non-empty-list<SpokenAudioFile>>
     */
    private static function recordings(array $files): array
    {
        $byNarrator = [];
        foreach ($files as $file) {
            $braces = preg_match('~\{([^{}]+)\}~', $file->stem(), $match) === 1 ? $match[1] : '';
            $byNarrator[self::comparable($file->narrator ?? $file->composer ?? $braces)][] = $file;
        }

        $firstNumbers = array_map(
            static fn (array $files): array => min(array_map(self::discAndNumber(...), $files)),
            $byNarrator,
        );

        return count(array_unique($firstNumbers, SORT_REGULAR)) === 1 ? array_values($byNarrator) : [$files];
    }

    /** @return array{int, int} */
    private static function discAndNumber(SpokenAudioFile $file): array
    {
        $numberInName = preg_match('/\d+/', $file->stem(), $match) === 1 ? (int) $match[0] : 1;

        return [$file->disc ?? 1, $file->track ?? $numberInName];
    }

    /**
     * The group of the folder's own files that the parts below it continue: the one with their album
     * tag, or the only one when a side has no album tag.
     *
     * @param list<non-empty-list<SpokenAudioFile>> $groups
     * @param non-empty-list<SpokenAudioFile>       $parts
     */
    private static function groupAboveParts(array $groups, array $parts): ?int
    {
        $albumsOfParts = self::albums($parts);
        $albumsOfGroups = array_map(self::albums(...), $groups);

        return array_find_key($albumsOfGroups, static fn (array $albums): bool => array_intersect($albums, $albumsOfParts) !== [])
            ?? (count($groups) === 1 && ($albumsOfParts === [] || $albumsOfGroups[0] === []) ? 0 : null);
    }

    /** @param non-empty-list<SpokenAudioFile> $files */
    private function book(string $folder, BookName $name, array $files): GroupedBook
    {
        return new GroupedBook($folder, $name, $this->playingOrder->of($files));
    }

    /**
     * The files name a book that shares its folder with others or lies in the folder of its author.
     *
     * @param non-empty-list<SpokenAudioFile> $files
     */
    private function nameOfGroup(string $folder, array $files, bool $shared): BookName
    {
        $nameOfFolder = $this->nameOfFolder($folder, $files);
        $commonName = $shared || self::isAuthor(NameReading::lastFolder($folder), $files) ? self::commonName($files) : '';
        if ($commonName === '') {
            return $nameOfFolder;
        }
        $nameOfFiles = $this->nameParser->parse($commonName);

        return $nameOfFiles->title === $nameOfFolder->title ? $nameOfFolder : self::placed($nameOfFiles, $folder, $files);
    }

    /** @param non-empty-list<SpokenAudioFile> $files */
    private function nameOfFolder(string $folder, array $files): BookName
    {
        return $folder === ''
            ? new BookName(null)
            : self::placed($this->nameParser->parse(NameReading::lastFolder($folder)), SpokenAudioFile::folderAbove($folder), $files);
    }

    /**
     * Adds what the folders above a book say: the series and above it the author, or the author alone.
     *
     * @param non-empty-list<SpokenAudioFile> $files
     */
    private static function placed(BookName $name, string $above, array $files): BookName
    {
        if ($above === '') {
            return $name;
        }

        $nearest = NameReading::lastFolder($above);
        $next = SpokenAudioFile::folderAbove($above);

        // A genre may stand above the author; the author's tag tells that folder from one of a series.
        return $next === '' || self::isAuthor($nearest, $files)
            ? $name->writtenBy($nearest)
            : $name->writtenBy(NameReading::lastFolder($next), $nearest);
    }

    /** @param non-empty-list<SpokenAudioFile> $files */
    private static function isAuthor(string $folderName, array $files): bool
    {
        $folderName = self::comparable($folderName);

        return $folderName !== '' && array_any(
            $files,
            static fn (SpokenAudioFile $file): bool => self::comparable($file->albumArtist ?? $file->artist ?? '') === $folderName,
        );
    }

    /**
     * The name of the files up to the first number or word in which they differ, or else what remains
     * without the numbers; empty when the names say no more than which part each file is.
     *
     * @param non-empty-list<SpokenAudioFile> $files
     */
    private static function commonName(array $files): string
    {
        $stems = array_map(static fn (SpokenAudioFile $file): string => NameReading::readable($file->stem()), $files);
        if (count($stems) === 1) {
            return $stems[0];
        }

        $pieces = array_map(static fn (string $stem): array => (array) preg_split('/(\d+)/', $stem, -1, PREG_SPLIT_DELIM_CAPTURE), $stems);
        $common = array_intersect_assoc(...$pieces);
        $start = '';
        for ($index = 0; isset($common[$index]); ++$index) {
            $start .= $common[$index];
        }
        $start = self::withoutPartWord($start);

        $texts = preg_replace('/\d+/', '#', $stems);

        return $start === '' && count(array_unique($texts)) === 1 ? self::withoutPartWord(implode('', $common)) : $start;
    }

    private static function withoutPartWord(string $name): string
    {
        $separators = ' .,:#-–—';

        return preg_replace(self::WORD_BEFORE_NUMBER, '', mb_trim($name, $separators)) |> strval(...) |> (static fn (string $name): string => mb_trim($name, $separators));
    }

    private static function namePattern(SpokenAudioFile $file): string
    {
        $stem = NameReading::readable($file->stem()) |> mb_strtolower(...);

        return preg_replace(self::PART_NUMBER, '#', $stem) . '.' . strtolower($file->extension());
    }

    /**
     * @param non-empty-list<SpokenAudioFile> $files
     *
     * @return list<string>
     */
    private static function albums(array $files): array
    {
        return array_map(self::album(...), $files) |> (static fn (array $albums): array => array_filter($albums, is_string(...))) |> array_unique(...) |> array_values(...);
    }

    /** The album tag in the form in which two are compared; null without one. */
    private static function album(SpokenAudioFile $file): ?string
    {
        $album = NameReading::readable($file->album ?? '') |> mb_strtolower(...);

        return $album !== '' ? $album : null;
    }

    /** A person's name in the form in which two are compared: `J. K. Ellis` is `J.K. Ellis`. */
    private static function comparable(string $name): string
    {
        return preg_replace('/[^\p{L}\p{N}]+/u', '', NameReading::readable($name)) |> strval(...) |> mb_strtolower(...);
    }
}
