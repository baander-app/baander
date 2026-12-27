<?php

declare(strict_types=1);

namespace Baander\DevWebsite\Content;

use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;
use Dom\Text;

/**
 * Finds the places where a rendered page writes the product's name in its ASCII spelling. Readers
 * see Bånder everywhere; Baander is left to code, commands, paths, addresses and identifiers.
 */
final class ProductName
{
    /** Elements whose text is code, or which no reader sees; the structured data names the ASCII spelling in a script. */
    private const array EXEMPT = ['code', 'kbd', 'pre', 'samp', 'script', 'style', 'template', 'var'];
    /** Attributes that a browser, a screen reader or a search engine shows as text. */
    private const array TEXT_ATTRIBUTES = ['alt', 'aria-description', 'aria-label', 'placeholder', 'title'];
    /** The name as a word of its own, not as part of a path, an address, a namespace or an identifier. */
    private const string PATTERN = '~(?<![\w/\\\\.@-])Baander(?![\w/\\\\]|\.\p{Ll})~u';
    /** How many characters of the surrounding text a finding shows on each side. */
    private const int CONTEXT = 40;

    /** @return list<string> the text around each misspelled name, in the order of the page */
    public static function misspelled(string $html): array
    {
        if (!str_contains($html, 'Baander')) {
            return [];
        }
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');

        $places = [];
        foreach (self::texts($document) as $text) {
            $places = [...$places, ...self::places($text)];
        }

        return $places;
    }

    /** @return \Generator<int, string> */
    private static function texts(Node $node): \Generator
    {
        if ($node instanceof Text) {
            yield $node->data;

            return;
        }
        if ($node instanceof Element) {
            yield from self::attributeTexts($node);
            if (in_array($node->localName, self::EXEMPT, true)) {
                return;
            }
        }
        foreach ($node->childNodes as $child) {
            yield from self::texts($child);
        }
    }

    /** @return \Generator<int, string> */
    private static function attributeTexts(Element $element): \Generator
    {
        $names = $element->localName === 'meta' ? ['content'] : self::TEXT_ATTRIBUTES;
        foreach ($names as $name) {
            if ($element->hasAttribute($name)) {
                yield (string) $element->getAttribute($name);
            }
        }
    }

    /** @return list<string> */
    private static function places(string $text): array
    {
        $line = trim((string) preg_replace('/\s+/u', ' ', $text));
        preg_match_all(self::PATTERN, $line, $matches, PREG_OFFSET_CAPTURE);

        return array_map(static fn(array $match): string => self::excerpt($line, $match[1]), $matches[0]);
    }

    /** @param int $offset the byte offset of the name in the text */
    private static function excerpt(string $text, int $offset): string
    {
        $before = substr($text, 0, $offset);
        $after = substr($text, $offset + strlen('Baander'));
        $start = mb_strlen($before) > self::CONTEXT ? '…' . mb_substr($before, -self::CONTEXT) : $before;
        $end = mb_strlen($after) > self::CONTEXT ? mb_substr($after, 0, self::CONTEXT) . '…' : $after;

        return $start . 'Baander' . $end;
    }
}
