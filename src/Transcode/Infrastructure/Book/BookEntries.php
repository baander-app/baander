<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Book;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** The files of an archive, told apart by their names: those that can hold text, and pictures and fonts. */
#[Exclude]
final readonly class BookEntries
{
    private const string PICTURE_OR_FONT = '/\.(?:jpe?g|jpe|jfif|png|gif|webp|avif|ttf|otf|ttc|woff2?)$/iD';

    /** Nothing that a client shows, and mostly the largest files of a book. */
    private const string OTHER = '~(?:\.(?:mp3|m4[abv]|aac|og[agv]|opus|wav|flac|mp4|webm|mov|avi|pdf|js|mjs|json|wasm|swf|smil?|pls|eot|bmp|tiff?|jxl|ico|psd|db|zip|bin)|(?:^|/)\.DS_Store|/)$~iD';

    /**
     * @param list<int> $texts      their numbers, in the order of the archive
     * @param list<int> $binaries   the numbers of the pictures and fonts
     * @param int       $textBytes  what the archive says that the texts take
     * @param array<int, int|null> $sizes in bytes by the number; null where the archive does not say it
     */
    private function __construct(public array $texts, public array $binaries, public int $textBytes, public array $sizes)
    {
    }

    /** @param string $list what `baander-comic list` wrote: a number, a size and a name in hexadecimal digits a line */
    public static function read(string $list, int $textLimit): self
    {
        $texts = $binaries = $sizes = [];
        $textBytes = 0;
        foreach (explode("\n", $list, -1) as $line) {
            [$number, $size, $name] = explode(' ', $line, 3);
            [$number, $size, $name] = [(int) $number, $size === '-1' ? null : (int) $size, (string) hex2bin($name)];
            $sizes[$number] = $size;
            if (preg_match(self::PICTURE_OR_FONT, $name) === 1) {
                $binaries[] = $number;
            } elseif (preg_match(self::OTHER, $name) !== 1) {
                $texts[] = $number;
                $textBytes += min($size ?? 0, $textLimit);
            }
        }

        return new self($texts, $binaries, $textBytes, $sizes);
    }
}
