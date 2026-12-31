<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Comic;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** The files of an archive, told apart by their names: the pages in their order, and what the comic says of itself. */
#[Exclude]
final readonly class ComicEntries
{
    private const string PICTURE = '/\.(?:jpe?g|jpe|jfif|png|webp|gif|avif|bmp|tiff?|jxl)$/iD';

    /** Hidden files, and the folder in which macOS keeps the attributes of each file under its name. */
    private const string IGNORED = '~(?:^|/)(?:\.|__MACOSX/)~';

    private const string INFO = '~(?:^|/)ComicInfo\.xml$~iD';

    /**
     * @param list<ComicEntry> $pages in reading order
     * @param ComicEntry|null  $info  the `ComicInfo.xml` nearest to the top
     */
    private function __construct(public array $pages, public ?ComicEntry $info)
    {
    }

    /** @param string $list what `baander-comic list` wrote: a number, a size and a name in hexadecimal digits a line */
    public static function read(string $list): self
    {
        $pages = [];
        $infos = [];
        foreach (explode("\n", $list, -1) as $line) {
            [$number, $size, $name] = explode(' ', $line, 3);
            $entry = new ComicEntry((int) $number, $size === '-1' ? null : (int) $size, str_replace('\\', '/', (string) hex2bin($name)));
            match (true) {
                preg_match(self::IGNORED, $entry->name) === 1 => null,
                preg_match(self::PICTURE, $entry->name) === 1 => $pages[] = $entry,
                preg_match(self::INFO, $entry->name) === 1 => $infos[] = $entry,
                default => null,
            };
        }
        // Stable, so that two entries of one name keep the order of the archive.
        $keys = array_map(static fn(ComicEntry $page): string => self::key($page->name), $pages);
        asort($keys, SORT_STRING);
        $pages = array_map(static fn(int $index): ComicEntry => $pages[$index], array_keys($keys));
        usort($infos, static fn(ComicEntry $one, ComicEntry $other): int => substr_count($one->name, '/') <=> substr_count($other->name, '/'));

        return new self($pages, $infos[0] ?? null);
    }

    /**
     * What orders the names as strings: folder by folder, and page 2 before page 10, because each number has
     * the count of its digits in front. The end of a folder's name stands before every character.
     */
    private static function key(string $name): string
    {
        $numbered = preg_replace_callback('/\d+/', static function (array $digits): string {
            $number = ltrim($digits[0], '0');

            return sprintf('0%04d%s', strlen($number), $number);
        }, strtolower($name));

        return str_replace('/', "\x01", (string) $numbered);
    }
}
