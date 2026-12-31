<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Book\Reader;

use Dom\Element;
use Dom\Node;
use Dom\Text;

/**
 * The contents of a book as it gives them itself, and where its back matter begins.
 *
 * @phpstan-type Entry array{title: string, depth: int, file: ?string, fragment: ?string}
 */
final class Contents
{
    private const int MAX_ENTRIES = 10_000;
    private const int MAX_DEPTH = 32;
    private const int MAX_TITLE = 1_000;

    /** The parts behind the text, by the words of EPUB 3 and of EPUB 2's guide. */
    private const array BACK_MATTER = [
        'backmatter', 'endnotes', 'rearnotes', 'footnotes', 'notes', 'index', 'bibliography', 'glossary', 'appendix', 'colophon',
    ];

    /** @var list<Entry> */
    public private(set) array $entries = [];

    /** @var list<array{type: string, file: ?string, fragment: ?string}> */
    private array $landmarks;

    private function __construct(private readonly Files $files, private readonly Package $package)
    {
        $this->landmarks = $package->guide;
    }

    public static function read(Files $files, Package $package): self
    {
        $contents = new self($files, $package);
        $navigation = $package->navigation();
        if ($navigation !== null) {
            $contents->readNavigation($navigation);
        }
        $ncx = $contents->entries === [] ? $package->ncx() : null;
        if ($ncx !== null) {
            $contents->readNcx($ncx);
        }

        return $contents;
    }

    /** @return list<array{type: string, file: ?string, fragment: ?string}> */
    public function backMatter(): array
    {
        return array_values(array_filter($this->landmarks, static fn(array $mark): bool => array_intersect(Package::words($mark['type']), self::BACK_MATTER) !== []));
    }

    public static function isBackMatter(string $types): bool
    {
        return in_array('backmatter', strtolower($types) |> Package::words(...), true);
    }

    /** The words of an element, with those that stand for a picture and without the readings of ruby. */
    public static function label(?Node $node): string
    {
        $words = $node === null ? '' : preg_replace('/[\s\x{A0}]+/u', ' ', self::words($node));

        return mb_substr(trim((string) $words), 0, self::MAX_TITLE, 'UTF-8');
    }

    /** `epub:type`, also in a document that the parser of HTML has read. */
    public static function types(Element $element): string
    {
        return $element->getAttributeNS('http://www.idpf.org/2007/ops', 'type') ?? $element->getAttribute('epub:type') ?? '';
    }

    private static function words(Node $node): string
    {
        $words = '';
        for ($child = $node->firstChild; $child !== null; $child = $child->nextSibling) {
            $words .= match (true) {
                $child instanceof Text => $child->data,
                !$child instanceof Element, CharacterCount::isReading($child->namespaceURI, $child->localName) => '',
                $child->localName === 'img' => $child->getAttribute('alt') ?? '',
                default => self::words($child),
            };
        }

        return $words;
    }

    private function readNavigation(string $name): void
    {
        $text = $this->files->text($name);
        $navigations = $text === null ? [] : iterator_to_array(Markup::document($text)->getElementsByTagNameNS('*', 'nav'), false);
        $isOf = static fn(string $type): callable => static fn(Element $nav): bool => in_array($type, Package::words(strtolower(self::types($nav))), true);
        $contents = array_find($navigations, $isOf('toc')) ?? (count($navigations) === 1 ? $navigations[0] : null);
        $list = $contents?->getElementsByTagNameNS('*', 'ol')->item(0);
        if ($list !== null) {
            $this->readList($list, $name, 0);
        }
        $landmarks = array_find($navigations, $isOf('landmarks'));
        foreach ($landmarks?->getElementsByTagNameNS('*', 'a') ?? [] as $link) {
            [$file, $fragment] = $this->target($link->getAttribute('href'), $name);
            $this->landmarks[] = ['type' => strtolower(self::types($link)), 'file' => $file, 'fragment' => $fragment];
        }
    }

    private function readList(Element $list, string $base, int $depth): void
    {
        foreach (self::children($list, 'li') as $item) {
            $label = self::children($item, 'a')[0] ?? self::children($item, 'span')[0] ?? null;
            // Some books put the link into another element.
            $link = $label?->localName === 'a' ? $label : $label?->getElementsByTagNameNS('*', 'a')->item(0);
            $title = $label === null ? '' : self::label($label);
            $isAdded = $this->add($title === '' ? trim($label?->getAttribute('title') ?? '') : $title, $depth, $link?->getAttribute('href'), $base);
            $below = self::children($item, 'ol')[0] ?? null;
            if ($below !== null && $depth < self::MAX_DEPTH) {
                $this->readList($below, $base, $isAdded ? $depth + 1 : $depth);
            }
        }
    }

    private function readNcx(string $name): void
    {
        $text = $this->files->text($name);
        $map = $text === null ? null : Markup::data($text)?->getElementsByTagNameNS('*', 'navMap')->item(0);
        if ($map !== null) {
            $this->readPoints($map, $name, 0);
        }
    }

    private function readPoints(Element $parent, string $base, int $depth): void
    {
        foreach (self::children($parent, 'navPoint') as $point) {
            $label = self::children($point, 'navLabel')[0] ?? null;
            $address = (self::children($point, 'content')[0] ?? null)?->getAttribute('src');
            $isAdded = $this->add($label === null ? '' : self::label($label), $depth, $address, $base);
            if ($depth < self::MAX_DEPTH) {
                $this->readPoints($point, $base, $isAdded ? $depth + 1 : $depth);
            }
        }
    }

    private function add(string $title, int $depth, ?string $address, string $base): bool
    {
        if ($title === '' || count($this->entries) >= self::MAX_ENTRIES) {
            return false;
        }
        [$file, $fragment] = $this->target($address, $base);
        $this->entries[] = ['title' => $title, 'depth' => $depth, 'file' => $file, 'fragment' => $fragment];

        return true;
    }

    /** @return array{?string, ?string} */
    private function target(?string $address, string $base): array
    {
        $target = Address::of($address ?? '', $base);

        return $address === null || $address === '' ? [null, null] : [$this->files->find($target), $target->fragment];
    }

    /** @return list<Element> */
    private static function children(Element $parent, string $name): array
    {
        $children = [];
        for ($child = $parent->firstElementChild; $child !== null; $child = $child->nextElementSibling) {
            if ($child->localName === $name) {
                $children[] = $child;
            }
        }

        return $children;
    }
}
