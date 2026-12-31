<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Book\Reader;

use App\Transcode\Infrastructure\Book\ReaderOutcome;
use Dom\Element;
use Dom\XMLDocument;

/** The package document of a book: its files, their reading order, and where the contents and the cover are. */
final readonly class Package
{
    private const string CONTAINER = 'META-INF/container.xml';
    private const string APPLE_OPTIONS = 'META-INF/com.apple.ibooks.display-options.xml';

    private const int MAX_SECTIONS = 10_000;

    /** @var array<string, PackageItem> by id */
    public array $items;

    /** @var list<SpineItem> */
    public array $spine;

    public bool $isRightToLeft;

    public PackageMetadata $metadata;

    /** @var list<array{type: string, file: string, fragment: ?string}> what EPUB 2 calls the guide */
    public array $guide;

    private function __construct(private Files $files, public string $name, private XMLDocument $document)
    {
        $this->metadata = PackageMetadata::read($document);
        $this->items = $this->readItems();
        $spine = $this->elements('spine')[0] ?? null;
        $this->isRightToLeft = match ($spine?->getAttribute('page-progression-direction')) {
            'rtl' => true,
            'ltr' => false,
            default => Language::isRightToLeft($this->metadata->language),
        };
        $this->spine = $this->readSpine();
        $this->guide = $this->readGuide();
    }

    public static function read(Files $files): self
    {
        $names = [];
        $container = self::parse($files, self::CONTAINER);
        foreach ($container?->getElementsByTagNameNS('*', 'rootfile') ?? [] as $root) {
            $names[] = $files->find(Address::of($root->getAttribute('full-path') ?? '', ''));
        }
        if (array_filter($names) === []) {
            $packages = array_filter($files->names(), static fn(string $name): bool => str_ends_with(strtolower($name), '.opf'));
            usort($packages, static fn(string $one, string $other): int => strlen($one) <=> strlen($other));
            $names = $packages;
        }
        foreach (array_filter($names) as $name) {
            $document = self::parse($files, $name);
            if ($document !== null) {
                return new self($files, $name, $document);
            }
        }

        throw new UnreadableBookException(ReaderOutcome::Damaged, 'the archive has no package document');
    }

    public static function parse(Files $files, string $name): ?XMLDocument
    {
        $found = $files->find(Address::of($name, ''));
        $text = $found === null ? null : $files->text($found);

        return $text === null ? null : Markup::data($text);
    }

    /** The document with the contents that EPUB 3 has. */
    public function navigation(): ?string
    {
        return array_find($this->items, static fn(PackageItem $item): bool => in_array('nav', $item->properties, true))?->name;
    }

    /** The table of contents that EPUB 2 has. */
    public function ncx(): ?string
    {
        $named = ($this->elements('spine')[0] ?? null)?->getAttribute('toc');
        $item = $this->items[$named ?? ''] ?? array_find($this->items, static fn(PackageItem $item): bool => $item->mediaType === 'application/x-dtbncx+xml')
            ?? array_find($this->items, static fn(PackageItem $item): bool => str_ends_with(strtolower($item->name), '.ncx'));

        return $item?->name;
    }

    /**
     * The files that can be or show the cover, the surest first.
     *
     * @return list<PackageItem>
     */
    public function covers(): array
    {
        $named = $this->metadata->cover;
        $covers = array_filter($this->items, static fn(PackageItem $item): bool => in_array('cover-image', $item->properties, true));
        if ($named !== null) {
            $covers[] = $this->items[$named] ?? $this->itemOf($this->files->find(Address::of($named, $this->name)));
        }
        foreach ($this->guide as $reference) {
            $covers[] = in_array($reference['type'], ['cover', 'other.ms-coverimage-standard', 'other.ms-coverimage'], true) ? $this->itemOf($reference['file']) : null;
        }
        $isNamedCover = static fn(PackageItem $item): bool => preg_match('~cover[^/]*$~i', $item->name) === 1 || stripos($item->id, 'cover') !== false;
        $covers = [...$covers, ...array_filter($this->items, static fn(PackageItem $item): bool => $item->kind() === 'picture' && $isNamedCover($item))];
        $covers[] = $this->itemOf($this->spine[0]->name ?? null);

        return array_values(array_filter($covers));
    }

    private function itemOf(?string $name): ?PackageItem
    {
        return $name === null ? null : array_find($this->items, static fn(PackageItem $item): bool => $item->name === $name);
    }

    /** @return array<string, PackageItem> */
    private function readItems(): array
    {
        $items = [];
        foreach ($this->elements('manifest item') as $element) {
            $name = $this->files->find(Address::of($element->getAttribute('href') ?? '', $this->name));
            $id = $element->getAttribute('id') ?? '';
            if ($name !== null) {
                $items[$id] ??= new PackageItem(
                    id: $id,
                    name: $name,
                    mediaType: strtolower(trim(explode(';', $element->getAttribute('media-type') ?? '')[0])),
                    properties: self::words($element->getAttribute('properties')),
                    fallback: $element->getAttribute('fallback'),
                );
            }
        }

        return $items;
    }

    /** @return list<SpineItem> */
    private function readSpine(): array
    {
        $isFixed = $this->metadata->isFixed || $this->isFixedForApple();
        $spine = [];
        $order = $this->elements('spine itemref');
        if (count($order) > self::MAX_SECTIONS) {
            throw new UnreadableBookException(ReaderOutcome::LimitReached, 'the reading order is too long');
        }
        foreach ($order as $element) {
            $item = $this->shown($element->getAttribute('idref') ?? '');
            $kind = $item?->kind();
            if ($item === null || $kind === null) {
                continue;
            }
            $properties = self::words($element->getAttribute('properties'));
            $spine[] = new SpineItem(
                name: $item->name,
                kind: $kind,
                isLinear: $element->getAttribute('linear') !== 'no',
                isFixed: match (true) {
                    in_array('rendition:layout-pre-paginated', $properties, true) => true,
                    in_array('rendition:layout-reflowable', $properties, true) => false,
                    default => $isFixed,
                },
                side: match (true) {
                    array_intersect(['page-spread-left', 'rendition:page-spread-left'], $properties) !== [] => 'left',
                    array_intersect(['page-spread-right', 'rendition:page-spread-right'], $properties) !== [] => 'right',
                    array_intersect(['page-spread-center', 'rendition:page-spread-center'], $properties) !== [] => 'center',
                    default => null,
                },
            );
        }

        return $spine;
    }

    /** An item, or the first of its fallbacks that a browser can show. */
    private function shown(string $id): ?PackageItem
    {
        $seen = [];
        while (isset($this->items[$id]) && !isset($seen[$id])) {
            $item = $this->items[$id];
            if ($item->kind() !== null) {
                return $item;
            }
            $seen[$id] = true;
            $id = $item->fallback ?? '';
        }

        return null;
    }

    /** Books made for Apple's reader before EPUB 3 say it in a file of their own. */
    private function isFixedForApple(): bool
    {
        foreach (self::parse($this->files, self::APPLE_OPTIONS)?->getElementsByTagNameNS('*', 'option') ?? [] as $option) {
            if ($option->getAttribute('name') === 'fixed-layout') {
                return trim($option->textContent ?? '') === 'true';
            }
        }

        return false;
    }

    /** @return list<array{type: string, file: string, fragment: ?string}> */
    private function readGuide(): array
    {
        $guide = [];
        foreach ($this->elements('guide reference') as $element) {
            $address = Address::of($element->getAttribute('href') ?? '', $this->name);
            $file = $this->files->find($address);
            if ($file !== null) {
                $guide[] = ['type' => strtolower(trim($element->getAttribute('type') ?? '')), 'file' => $file, 'fragment' => $address->fragment];
            }
        }

        return $guide;
    }

    /** @return list<Element> the elements of the last name that lie in one of the first, whatever their namespace is */
    private function elements(string $path): array
    {
        [$name, $child] = explode(' ', $path) + [1 => null];
        $elements = iterator_to_array($this->document->getElementsByTagNameNS('*', $name), false);

        return $child === null ? $elements : array_merge(...array_map(
            static fn(Element $element): array => iterator_to_array($element->getElementsByTagNameNS('*', $child), false),
            $elements,
        ));
    }

    /** @return list<string> */
    public static function words(?string $list): array
    {
        return preg_split('/[ \t\n\r\f]+/', $list ?? '', flags: PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
