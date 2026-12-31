<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Book\Reader;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** Where an address in a book leads: to a file of the book, or out of it. */
#[Exclude]
final readonly class Address
{
    private const string WEB = '~^(?:https?://|mailto:)[^\s\x00-\x1F\x7F]+$~iD';
    private const int MAX_WEB_BYTES = 2048;

    /**
     * @param list<string> $files    the names that the address can mean, the likeliest first; none when it leads out
     * @param string|null  $fragment the id of an element
     * @param string|null  $web      an address that a browser or a mail program can open
     */
    private function __construct(public array $files, public ?string $fragment = null, public ?string $web = null)
    {
    }

    /** @param string $base the name of the file that holds the address */
    public static function of(string $address, string $base): self
    {
        // As a browser does: white space around it and line ends in it are no part of an address.
        $address = str_replace(["\t", "\n", "\r"], '', trim($address, " \t\n\r\f"));
        if (preg_match('~^(?:[a-z][a-z0-9+.-]*:|//|\\\\\\\\)~i', $address) === 1) {
            return new self([], web: strlen($address) <= self::MAX_WEB_BYTES && preg_match(self::WEB, $address) === 1 ? $address : null);
        }
        [$rest, $fragment] = explode('#', $address, 2) + [1 => ''];
        $path = explode('?', $rest, 2)[0];
        $files = $path === '' ? [$base] : [self::resolve(rawurldecode($path), $base), self::resolve($path, $base)];

        return new self(array_values(array_unique($files)), $fragment === '' ? null : mb_scrub(rawurldecode($fragment), 'UTF-8'));
    }

    /** A path that leaves the archive ends at its top, as one does at the top of a web server. */
    private static function resolve(string $path, string $base): string
    {
        $path = str_replace('\\', '/', $path);
        $folder = str_starts_with($path, '/') ? '' : substr($base, 0, (int) strrpos('/' . $base, '/'));
        $parts = [];
        foreach (explode('/', $folder . $path) as $part) {
            if ($part === '..') {
                array_pop($parts);
            } elseif ($part !== '' && $part !== '.') {
                $parts[] = $part;
            }
        }

        return implode('/', $parts);
    }
}
