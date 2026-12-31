<?php

declare(strict_types=1);

namespace App\Books\Domain\Service;

use App\Books\Domain\ValueObject\BookFacts;
use App\Shared\Domain\Service\NameKey;

/** Reads a title, and an author and a year if it has them, in the name of a file that states no title itself. */
final readonly class BookFileName
{
    private const string YEAR = '~\s*[(\[](1\d{3}|20\d{2})[)\]]\s*$~u';

    /** @param string $path below the folder of the library */
    public static function read(string $path): BookFacts
    {
        $folders = explode('/', $path);
        $file = (string) array_pop($folders);
        $stem = self::spaced(pathinfo($file, PATHINFO_FILENAME));
        $name = StatedFacts::line(preg_replace(self::YEAR, '', $stem)) ?? StatedFacts::line($file) ?? '"' . mb_scrub($file) . '"';
        $year = preg_match(self::YEAR, $stem, $match) === 1 ? (int) $match[1] : null;

        // `Author - Title` and `Title - Author` look alike; a folder with the name of the author tells them apart.
        $parts = preg_split('~\s+[-–—]\s+~u', $name, 2) ?: [$name];
        $people = array_map(static fn (string $folder): string => NameKey::of(self::spaced($folder)), $folders);
        $author = count($parts) < 2 ? null : array_find_key($parts, static fn (string $part): bool => in_array(NameKey::of($part), $people, true));

        return $author === null
            ? new BookFacts(title: $name, year: $year)
            : new BookFacts(title: $parts[1 - $author], authors: [$parts[$author]], year: $year);
    }

    private static function spaced(string $name): string
    {
        return strtr(mb_scrub($name), '_', ' ');
    }
}
