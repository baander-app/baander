<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure\Feed;

/** Finds the feed that a web page names in its head, without building a tree of a page from outside. */
final readonly class FeedLink
{
    /** A page names its feed at the beginning. */
    private const int PAGE_BYTES = 1_048_576;

    /** What of a tag is looked at. */
    private const int TAG_BYTES = 4096;

    /** A page has some for its styles and its icons. */
    private const int MOST_LINKS = 1000;

    private const string ATTRIBUTE = '~([a-z]+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))~i';

    /** @return ?string the address as the page writes it, which can be relative to that of the page */
    public static function in(string $path): ?string
    {
        $page = (string) file_get_contents($path, length: self::PAGE_BYTES);
        $at = 0;
        for ($link = 0; $link < self::MOST_LINKS && ($at = stripos($page, '<link', $at)) !== false; ++$link) {
            $tag = substr($page, $at, strcspn($page, '>', $at, self::TAG_BYTES));
            $at += strlen($tag);
            preg_match_all(self::ATTRIBUTE, $tag, $found, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
            $attributes = [];
            foreach ($found as $one) {
                $attributes[strtolower((string) $one[1])] ??= $one[2] ?? $one[3] ?? $one[4] ?? '';
            }
            $isFeed = in_array('alternate', preg_split('/\s+/', strtolower($attributes['rel'] ?? '')) ?: [], true)
                && strtolower(trim($attributes['type'] ?? '')) === 'application/rss+xml';
            $address = trim(html_entity_decode($attributes['href'] ?? '', ENT_QUOTES | ENT_HTML5));
            if ($isFeed && $address !== '') {
                return $address;
            }
        }

        return null;
    }
}
