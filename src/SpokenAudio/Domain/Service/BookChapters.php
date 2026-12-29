<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\Service;

use App\SpokenAudio\Domain\ValueObject\Chapter;
use App\SpokenAudio\Domain\ValueObject\PlayedFile;

/**
 * The chapters of a book, with times from its beginning. They come from the lists of its files. A
 * file without a list is a chapter itself when the book has several files.
 */
final readonly class BookChapters
{
    /** A shorter one is what rounding leaves at the end of a file. */
    private const int SHORTEST = 100;

    private const string NUMBER_AND_TITLE = '~^\d{1,4}\s*[-–—.:]?\s+(?<title>.*\p{L}.*)$~u';

    /**
     * @param list<PlayedFile> $files in playing order
     *
     * @return list<Chapter>
     */
    public function of(array $files): array
    {
        $listOfBook = self::repeatedList($files);
        if ($listOfBook !== null) {
            $lengths = array_column($files, 'length');

            return self::clipped($listOfBook, 0, array_sum($lengths));
        }

        $titles = self::fileTitles($files);
        $chapters = [];
        $offset = 0;
        foreach ($files as $index => $file) {
            $own = self::clipped($file->chapters, $offset, $file->length);
            if ($own === [] && count($files) > 1) {
                $own = [new Chapter($titles[$index], $offset, $offset + $file->length)];
            }
            array_push($chapters, ...$own);
            $offset += $file->length;
        }

        return $chapters;
    }

    /**
     * The list of the whole book, which some programs write into each of its files.
     *
     * @param list<PlayedFile> $files
     *
     * @return list<Chapter>|null
     */
    private static function repeatedList(array $files): ?array
    {
        $list = $files[0]->chapters ?? [];

        return count($files) > 1 && count($list) > 1 && array_all($files, static fn (PlayedFile $file): bool => $file->chapters == $list)
            ? $list
            : null;
    }

    /**
     * @param list<Chapter> $chapters
     *
     * @return list<Chapter>
     */
    private static function clipped(array $chapters, int $offset, int $length): array
    {
        $clipped = [];
        foreach ($chapters as $chapter) {
            $end = min($chapter->end, $length);
            if ($end - $chapter->start >= self::SHORTEST) {
                $clipped[] = new Chapter($chapter->title, $offset + $chapter->start, $offset + $end);
            }
        }

        return $clipped;
    }

    /**
     * What names each file: its title tag, unless the tags name the book, or else the text behind the
     * number in its name.
     *
     * @param list<PlayedFile> $files
     *
     * @return list<?string>
     */
    private static function fileTitles(array $files): array
    {
        $tags = array_column($files, 'title') |> (static fn (array $titles): array => array_filter($titles, is_string(...)));
        $tagsNameChapters = count(array_unique($tags)) > 1;

        return array_map(static function (PlayedFile $file) use ($tagsNameChapters): ?string {
            $name = NameReading::readable($file->stem);

            return ($tagsNameChapters ? $file->title : null)
                ?? (preg_match(self::NUMBER_AND_TITLE, $name, $match) === 1 ? $match['title'] : null);
        }, $files);
    }
}
