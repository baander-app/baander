<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Book\Reader;

use Dom\Attr;
use Dom\Document;
use Dom\Element;
use Dom\Text;
use DOMException;

/** Writes the sections and drawings of a book anew from the nodes that AllowedNodes lets through, and counts the characters of a section. */
final class SectionWriter
{
    /** Browsers stop at 512; what lies deeper stays without its elements. */
    private const int MAX_DEPTH = 256;

    private const string XHTML_ROOT = '<html xmlns="' . CharacterCount::XHTML . '" xmlns:epub="' . AllowedNodes::EPUB . '"';


    /** The sizes that a browser gives `<font size>`, from 1 to 7. */
    private const array FONT_SIZES = [1 => '0.625rem', '0.8125rem', '1rem', '1.125rem', '1.5rem', '2rem', '3rem'];

    private CharacterCount $count;

    private string $base = '';

    /** What leads from the written file to the top of the prepared form. */
    private string $toRoot = '';

    private float $root = 1.0;

    /** @var list<array{title: string, level: int, key: string}> */
    private array $headings = [];

    private int $depth = 0;

    /** The parts of the drawings in the document at hand; null where nothing is written. */
    private ?DrawingParts $parts = null;

    /**
     * @param array<string, int> $sections the numbers of the sections by the names of their files
     * @param bool               $isCounting whether the caller wants the count alone, which no style changes
     */
    public function __construct(
        private readonly Files $files,
        private readonly Resources $resources,
        private readonly Styles $styles,
        private readonly array $sections,
        private readonly ?string $language,
        private readonly bool $isCounting,
    ) {
        $this->count = new CharacterCount();
    }

    public function section(SpineItem $item): WrittenSection
    {
        [$this->base, $this->toRoot, $this->count, $this->headings] = [$item->name, '', new CharacterCount(), []];

        return match ($item->kind) {
            'picture' => $this->pictureSection($item),
            'drawing' => $this->drawingSection($item),
            default => $this->documentSection($item),
        };
    }

    /** A drawing that a section shows as a picture. It lies in the folder of the pictures and cannot open other files there. */
    public function drawing(string $name, string $text): ?string
    {
        // It is met in the middle of a section.
        $document = Markup::document($text);
        $outer = [$this->base, $this->toRoot, $this->count, $this->depth, $this->parts];
        [$this->base, $this->toRoot, $this->count, $this->depth] = [$name, '../', new CharacterCount(), 0];
        $this->parts = $this->partsOf($document, $this->sheets($document, $text));
        $svg = self::rootOf($document);
        $drawing = $svg === null ? null : $this->element($svg, null, false, $this->sheetsBefore($text));
        [$this->base, $this->toRoot, $this->count, $this->depth, $this->parts] = $outer;

        return $drawing;
    }

    private function documentSection(SpineItem $item): WrittenSection
    {
        $text = (string) $this->files->text($item->name);
        $document = Markup::document($text);
        $root = $document->documentElement;
        $body = $document->getElementsByTagNameNS('*', 'body')->item(0);
        $size = $item->isFixed ? self::viewport($document) : null;
        $sheets = $this->isCounting ? [] : $this->sheets($document, $text);
        $this->root = $this->rootSize($sheets, $root);
        $this->parts = $this->partsOf($document, $sheets);
        $head = $this->head(Contents::label($document->getElementsByTagNameNS('*', 'title')->item(0)), $sheets);
        $contents = $body === null ? '' : $this->children($body, CharacterCount::XHTML, true);

        return $this->written(
            ($root === null ? '' : $this->attributes($root, 'html', StyleSubject::Root)) . $this->languageOf($root),
            $head,
            '<body' . ($body === null ? '' : $this->attributes($body, 'body', StyleSubject::Body)) . ($this->lacksDirection($root, $body, $sheets) ? ' dir="rtl"' : '') . '>' . $contents . '</body>',
            $body !== null && Contents::isBackMatter(Contents::types($body)),
            $size,
        );
    }

    private function drawingSection(SpineItem $item): WrittenSection
    {
        $text = (string) $this->files->text($item->name);
        $document = Markup::document($text);
        $svg = self::rootOf($document);
        $this->root = 1.0;
        $this->parts = $this->partsOf($document, $this->isCounting ? [] : $this->sheets($document, $text));
        $head = $this->head(Contents::label($svg?->getElementsByTagNameNS('*', 'title')->item(0)), []);
        $drawing = $svg === null ? '' : $this->element($svg, CharacterCount::XHTML, true, $this->sheetsBefore($text));
        $size = $item->isFixed && $svg !== null ? self::sizeOf($svg) : null;

        return $this->written($this->languageOf($svg), $head, '<body style="margin:0">' . $drawing . '</body>', false, $size);
    }

    private function pictureSection(SpineItem $item): WrittenSection
    {
        $name = $this->resources->name('/' . rawurlencode($item->name), '');
        $this->count->picture();
        $body = '<body style="margin:0"><img alt=""' . ($name === null ? '' : self::quoted('src', $name))
            . ' style="display:block;margin:auto;max-width:100%;max-height:calc(100 * var(--book-height))"/></body>';

        return $this->written($this->languageOf(null), $this->head('', []), $body, false, null);
    }

    /** @param array{float, float}|null $size */
    private function written(string $attributes, string $head, string $body, bool $isBackMatter, ?array $size): WrittenSection
    {
        $headings = array_map(fn(array $heading): array => [
            'title' => $heading['title'],
            'level' => $heading['level'],
            'place' => (int) $this->count->place($heading['key']),
        ], $this->headings);

        return new WrittenSection(
            xhtml: '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . self::XHTML_ROOT . $attributes . '>' . $head . $body . "</html>\n",
            count: $this->count,
            headings: $headings,
            isBackMatter: $isBackMatter,
            size: $size,
        );
    }

    /**
     * The styles of a document in their order, also those that it has in its body, where the text of a style
     * would count.
     *
     * @return list<array{file: ?string, css: string, media: string}>
     */
    private function sheets(Document $document, string $text): array
    {
        $sheets = [];
        foreach (Markup::styleSheets($text) as $address) {
            $sheets[] = ['file' => $this->styles->find($address, $this->base), 'css' => '', 'media' => ''];
        }
        foreach ($document->getElementsByTagNameNS('*', '*') as $element) {
            if (!in_array($element->localName, ['link', 'style'], true) || $element->namespaceURI === CharacterCount::SVG) {
                continue;
            }
            $media = $element->getAttribute('media') ?? '';
            if ($element->localName === 'style') {
                $sheets[] = ['file' => null, 'css' => $element->textContent ?? '', 'media' => $media];
                continue;
            }
            $relations = Package::words(strtolower($element->getAttribute('rel') ?? ''));
            if (in_array('stylesheet', $relations, true) && !in_array('alternate', $relations, true)) {
                $sheets[] = ['file' => $this->styles->find($element->getAttribute('href') ?? '', $this->base), 'css' => '', 'media' => $media];
            }
        }

        return array_values(array_filter($sheets, static fn(array $sheet): bool => $sheet['file'] !== null || $sheet['css'] !== ''));
    }

    /**
     * The size that the publisher gives the root. The client sets its own there, so everything that is measured
     * against the root is multiplied by this one.
     *
     * @param list<array{file: ?string, css: string, media: string}> $sheets
     */
    private function rootSize(array $sheets, ?Element $root): float
    {
        $size = null;
        foreach ($sheets as $sheet) {
            $set = $sheet['file'] === null ? $this->styles->embedded($sheet['css'], $this->base, new StyleLengths())->rootSize : $this->styles->rootSize($sheet['file']);
            $size = $set ?? $size;
        }
        $style = $this->isCounting ? '' : $root?->getAttribute('style') ?? '';
        if ($style !== '') {
            $size = $this->styles->embedded(':root{' . $style . '}', $this->base, new StyleLengths())->rootSize ?? $size;
        }

        return round($size ?? 1.0, 4);
    }

    /** @param list<array{file: ?string, css: string, media: string}> $sheets that stand before the drawings */
    private function partsOf(Document $document, array $sheets): ?DrawingParts
    {
        if ($this->isCounting) {
            return null;
        }
        $styled = [];
        foreach ($sheets as $sheet) {
            $parts = $sheet['file'] === null ? $this->styles->embedded($sheet['css'], $this->base, new StyleLengths())->parts : $this->styles->parts($sheet['file']);
            $styled = [...$styled, ...$parts];
        }
        foreach ($document->getElementsByTagNameNS(CharacterCount::SVG, 'style') as $style) {
            $styled = [...$styled, ...$this->styles->embedded($style->textContent ?? '', $this->base, new StyleLengths())->parts];
        }

        return new DrawingParts($document, $styled);
    }

    /** @param list<array{file: ?string, css: string, media: string}> $sheets */
    private function head(string $title, array $sheets): string
    {
        $head = '<title>' . self::escaped(Markup::clean($title)) . '</title>';
        if ($this->root !== 1.0) {
            // It stands before all others, so that every rule of the book for the body wins.
            $head .= '<style>:where(body){font-size:' . StyleLengths::number($this->root) . 'em}</style>';
        }
        foreach ($sheets as $sheet) {
            $media = self::trimmed($sheet['media']) === '' ? '' : self::quoted('media', $this->condition($sheet['media']));
            if ($sheet['file'] !== null) {
                $name = $this->styles->name($sheet['file'], $this->root);
                $head .= $name === null ? '' : '<link rel="stylesheet" type="text/css"' . self::quoted('href', $name) . $media . '/>';
                continue;
            }
            $style = $this->styles->embedded($sheet['css'], $this->base, new StyleLengths($this->root));
            $css = implode('', $style->namespaces) . $style->css;
            $head .= $css === '' ? '' : '<style' . $media . '>' . self::escaped(Markup::clean($css)) . '</style>';
        }

        return '<head>' . $head . '</head>';
    }

    /** A condition that cannot be read holds for nothing, as in a browser. */
    private function condition(string $media): string
    {
        return $this->styles->condition($media) ?? 'not all';
    }

    /**
     * The sheets that stand before a drawing, as a style in it: a drawing in the folder of the pictures can open none.
     *
     * @return string the element to put at the start of the drawing
     */
    private function sheetsBefore(string $text): string
    {
        $css = '';
        foreach ($this->isCounting ? [] : Markup::styleSheets($text) as $address) {
            $css .= $this->styles->embedded('@import ' . StyleToken::string(Markup::clean($address)) . ';', $this->base, new StyleLengths(isDrawing: true), $this->toRoot)->css;
        }

        return $css === '' ? '' : '<style>' . self::escaped(Markup::clean($css)) . '</style>';
    }

    private function languageOf(?Element $root): string
    {
        return self::statedLanguage($root) !== null || $this->language === null ? '' : self::quoted('lang', $this->language) . self::quoted('xml:lang', $this->language);
    }

    private static function statedLanguage(?Element $element): ?string
    {
        return $element?->getAttributeNS(AllowedNodes::XML, 'lang') ?? $element?->getAttribute('xml:lang') ?? $element?->getAttribute('lang');
    }

    /**
     * Whether a section is written from right to left and says so nowhere, neither in its document nor in its
     * styles. Its letters have to agree, because the language can be that of the book alone.
     *
     * @param list<array{file: ?string, css: string, media: string}> $sheets
     */
    private function lacksDirection(?Element $root, ?Element $body, array $sheets): bool
    {
        if ($this->isCounting || !Language::isRightToLeft(self::statedLanguage($body) ?? self::statedLanguage($root) ?? $this->language)) {
            return false;
        }
        if (!Language::isWrittenRightToLeft($this->count->contents())) {
            return false;
        }
        $elements = array_filter([$root, $body]);
        $isStated = static fn(Element $element): bool => $element->hasAttribute('dir') || preg_match('/(?:^|[;\s])direction\s*:/i', $element->getAttribute('style') ?? '') === 1;
        if (array_any($elements, $isStated)) {
            return false;
        }
        foreach ($sheets as $sheet) {
            $selectors = $sheet['file'] === null ? $this->styles->embedded($sheet['css'], $this->base, new StyleLengths())->directed : $this->styles->directed($sheet['file']);
            foreach ($selectors as $selector) {
                if (array_any($elements, static fn(Element $element): bool => self::matches($element, $selector))) {
                    return false;
                }
            }
        }

        return true;
    }

    private static function matches(Element $element, string $selector): bool
    {
        try {
            return $element->matches($selector);
        } catch (DOMException) {
            return false;
        }
    }

    /** @param bool $isCounted false inside of a picture and of a reading */
    private function children(Element $parent, ?string $namespace, bool $isCounted): string
    {
        $written = '';
        for ($node = $parent->firstChild; $node !== null; $node = $node->nextSibling) {
            if ($node instanceof Text) {
                $text = Markup::clean($node->data);
                $written .= self::escaped($text);
                if ($isCounted) {
                    $this->count->text($text);
                }
            } elseif ($node instanceof Element) {
                $written .= $this->element($node, $namespace, $isCounted);
            }
        }

        return $written;
    }

    /**
     * @param string|null $namespace that of the written parent
     * @param string      $inside    what to write at the start of the element
     */
    private function element(Element $element, ?string $namespace, bool $isCounted, string $inside = ''): string
    {
        $own = self::namespaceOf($element);
        $name = AllowedNodes::element($own, $element->localName);
        if ($name === false) {
            return '';
        }
        if ($own === CharacterCount::XHTML && in_array($element->localName, ['object', 'embed'], true)
            && $this->resources->isPicture($element->getAttribute($element->localName === 'object' ? 'data' : 'src') ?? '', $this->base)
        ) {
            return $this->objectAsPicture($element, $isCounted);
        }
        if ($name === true || $this->depth >= self::MAX_DEPTH) {
            return $this->anchorOf($element, $namespace, $isCounted) . $this->contentsOf($element, $own, $namespace, $isCounted);
        }
        if (AllowedNodes::isAnimation($name) && $own === CharacterCount::SVG && !AllowedNodes::isAnimatable($element->getAttribute('attributeName') ?? 'transform')) {
            return '';
        }

        return $this->allowed($element, $name, $own, $namespace, $isCounted, $inside);
    }

    private function allowed(Element $element, string $name, ?string $own, ?string $namespace, bool $isCounted, string $inside): string
    {
        $isBlock = $isCounted && $own === CharacterCount::XHTML && AllowedNodes::isBlock($name);
        if ($isBlock) {
            $this->count->block();
        }
        $this->mark($element, $isCounted);
        $isPicture = CharacterCount::isPicture($own, $name);
        if ($isPicture && $isCounted) {
            $this->count->picture();
        }
        $isHeading = $isCounted && preg_match('/^h[1-6]$/D', $name) === 1;
        if ($isHeading) {
            // No id of a book holds a space.
            $key = 'heading ' . count($this->headings);
            $this->headings[] = ['title' => Contents::label($element), 'level' => (int) $name[1], 'key' => $key];
            $this->count->mark($key);
        }
        $start = '<' . $name . ($own === $namespace ? '' : self::quoted('xmlns', (string) $own)) . $this->attributes($element, $name, StyleSubject::Other);
        if ($own === CharacterCount::XHTML && AllowedNodes::isVoid($name)) {
            return $start . '/>' . ($name === 'img' ? '' : $this->children($element, $namespace, $isCounted));
        }
        ++$this->depth;
        $contents = $own === CharacterCount::SVG && $name === 'style'
            ? $this->styleOf($element)
            : $this->children($element, $own, $isCounted && !$isPicture && !CharacterCount::isReading($own, $name));
        --$this->depth;
        if ($isBlock) {
            $this->count->block();
        }

        return $start . '>' . $inside . $contents . '</' . $name . '>';
    }

    /** Ids inside of a picture stand at the picture. */
    private function mark(Element $element, bool $isCounted): void
    {
        $id = self::idOf($element);
        if ($id !== '') {
            $this->count->mark($id, isInside: !$isCounted && $this->count->length() > 0);
        }
    }

    /** The id that an element gets when it is written. */
    public static function idOf(Element $element): string
    {
        $id = $element->getAttribute('id') ?? $element->getAttributeNS(AllowedNodes::XML, 'id') ?? '';
        // The way in which HTML named the target of a link before it had ids.
        $id = $id === '' && $element->localName === 'a' ? $element->getAttribute('name') ?? '' : $id;

        return self::trimmed(Markup::clean($id));
    }

    /** An element that does not stay can still be the target of a link. */
    private function anchorOf(Element $element, ?string $namespace, bool $isCounted): string
    {
        $id = self::idOf($element);
        if ($id === '' || $element->localName === 'body') {
            return '';
        }
        $this->mark($element, $isCounted);

        return $namespace === CharacterCount::XHTML ? '<span' . self::quoted('id', $id) . '></span>' : '';
    }

    /** What stays of an element that does not: its contents, or of a choice the first part that a browser can show. */
    private function contentsOf(Element $element, ?string $own, ?string $namespace, bool $isCounted): string
    {
        if ($own !== AllowedNodes::EPUB || $element->localName !== 'switch') {
            return $this->children($element, $namespace, $isCounted);
        }
        $known = [CharacterCount::XHTML, CharacterCount::SVG, CharacterCount::MATHML];
        for ($part = $element->firstElementChild; $part !== null; $part = $part->nextElementSibling) {
            if ($part->localName === 'default' || ($part->localName === 'case' && in_array($part->getAttribute('required-namespace'), $known, true))) {
                return $this->children($part, $namespace, $isCounted);
            }
        }

        return '';
    }

    private function objectAsPicture(Element $object, bool $isCounted): string
    {
        $this->mark($object, $isCounted);
        if ($isCounted) {
            $this->count->picture();
        }
        $name = $this->resources->name($object->getAttribute($object->localName === 'object' ? 'data' : 'src') ?? '', $this->base);

        return '<img' . $this->attributes($object, 'img', StyleSubject::Other)
            . self::quoted('alt', Markup::clean(Contents::label($object)))
            . ($name === null ? '' : self::quoted('src', $this->toRoot . $name)) . '/>';
    }

    private function styleOf(Element $style): string
    {
        if ($this->isCounting) {
            return '';
        }
        $css = $this->styles->embedded($style->textContent ?? '', $this->base, new StyleLengths(isDrawing: true), $this->toRoot)->css;

        return self::escaped(Markup::clean($css));
    }

    private function attributes(Element $element, string $name, StyleSubject $subject): string
    {
        if ($this->isCounting) {
            return '';
        }
        $namespace = self::namespaceOf($element);
        $written = [];
        foreach ($element->attributes as $attribute) {
            foreach ($this->attribute($element, $attribute, $name, $namespace, $subject) as $key => $value) {
                $written[$key] ??= $value;
            }
        }
        $id = self::idOf($element);
        $written = $id === '' || $this->parts?->isRefused($id) === true ? $written : ['id' => $id] + $written;
        if ($name === 'font' && isset($written['size'])) {
            $written['style'] = self::fontSize($written['size']) . ($written['style'] ?? '');
            unset($written['size']);
        }
        $css = '';
        foreach ($written as $key => $value) {
            $css .= self::quoted($key, $value);
        }

        return $css;
    }

    /** @return array<string, string> */
    private function attribute(Element $element, Attr $attribute, string $elementName, ?string $namespace, StyleSubject $subject): array
    {
        $name = match ($attribute->namespaceURI) {
            null, '' => $attribute->localName,
            AllowedNodes::XLINK => 'xlink:' . $attribute->localName,
            AllowedNodes::XML => 'xml:' . $attribute->localName,
            AllowedNodes::EPUB => 'epub:' . $attribute->localName,
            default => '',
        };
        $value = Markup::clean($attribute->value);

        return match (true) {
            $name === 'id', $name === '' => [],
            $name === 'href', $name === 'xlink:href' => $this->link($elementName, $namespace, $value),
            $name === 'src' => $namespace === CharacterCount::XHTML && $elementName === 'img' && $element->localName === 'img' ? $this->picture('src', $value) : [],
            $name === 'style' => $this->style($value, $namespace, $subject),
            // The prefix is declared at the top of a section.
            $name === 'epub:type' => $this->toRoot === '' ? [$name => $value] : [],
            $name === 'xml:lang', $name === 'xml:space' && $namespace === CharacterCount::SVG => [$name => $value],
            $name === 'usemap' => str_starts_with($value, '#') ? [$name => $value] : [],
            $name === 'name' => $elementName === 'map' ? [$name => $value] : [],
            $name === 'hidden' => [$name => $name],
            $namespace === CharacterCount::SVG && AllowedNodes::isAnimation($elementName) && AllowedNodes::isAnimatedValue($name) => $this->property($name, explode(';', $value)),
            $namespace === CharacterCount::SVG && AllowedNodes::isProperty($name) => $this->property($name, [$value]),
            AllowedNodes::attribute($namespace, $name) => [$name => $value],
            default => [],
        };
    }

    /**
     * @param list<string> $values
     *
     * @return array<string, string>
     */
    private function property(string $name, array $values): array
    {
        $rewritten = array_map(fn(string $value): ?string => $this->styles->value($value, $this->base, $this->toRoot), $values);

        return in_array(null, $rewritten, true) ? [] : [$name => implode(';', $rewritten)];
    }

    /** @return array<string, string> */
    private function style(string $css, ?string $namespace, StyleSubject $subject): array
    {
        $rewritten = $this->styles->attribute($css, $this->base, new StyleLengths($this->root, isDrawing: $namespace === CharacterCount::SVG), $subject, $this->toRoot);

        return $rewritten === '' ? [] : ['style' => rtrim($rewritten, ';')];
    }

    /** @return array<string, string> */
    private function picture(string $attribute, string $address): array
    {
        $name = $this->resources->name($address, $this->base);

        return $name === null ? [] : [$attribute => $this->toRoot . $name];
    }

    /** @return array<string, string> */
    private function link(string $element, ?string $namespace, string $address): array
    {
        if ($namespace === CharacterCount::SVG && ($element === 'image' || $element === 'feImage')) {
            return $this->picture('href', $address);
        }
        $target = Address::of($address, $this->base);
        $file = $target->web === null ? $this->files->find($target) : null;
        $fragment = $target->fragment === null ? '' : '#' . str_replace('%', '%25', Markup::clean($target->fragment));
        $isLink = $element === 'a' || $element === 'area';
        if ($file === $this->base) {
            // A drawing names its own parts, such as the gradient that another one begins with.
            return match (true) {
                $fragment !== '' => ['href' => $fragment],
                $isLink && isset($this->sections[$file]) => ['href' => $this->sections[$file] . '.xhtml'],
                default => [],
            };
        }

        return match (true) {
            !$isLink => [],
            $target->web !== null => ['data-outside' => $target->web],
            $file !== null && isset($this->sections[$file]) => ['href' => $this->sections[$file] . '.xhtml' . $fragment],
            default => [],
        };
    }

    private static function fontSize(string $size): string
    {
        $number = (int) $size;
        $size = preg_match('/^\s*[+-]/', $size) === 1 ? 3 + $number : $number;

        return $number === 0 ? '' : 'font-size:' . self::FONT_SIZES[max(1, min(7, $size))] . ';';
    }

    /** Some old books forget the namespace of XHTML. */
    private static function namespaceOf(Element $element): ?string
    {
        return $element->namespaceURI === null && $element->ownerDocument?->documentElement?->namespaceURI === null ? CharacterCount::XHTML : $element->namespaceURI;
    }

    private static function rootOf(Document $document): ?Element
    {
        $root = $document->documentElement;

        return $root?->localName === 'svg' ? $root : $document->getElementsByTagNameNS(CharacterCount::SVG, 'svg')->item(0);
    }

    /** @return array{float, float}|null */
    private static function viewport(Document $document): ?array
    {
        foreach ($document->getElementsByTagNameNS('*', 'meta') as $meta) {
            if (strtolower($meta->getAttribute('name') ?? '') === 'viewport') {
                $content = $meta->getAttribute('content') ?? '';
                preg_match('/(?:^|[\s,;])width\s*=\s*(\d+(?:\.\d+)?)/i', $content, $width);
                preg_match('/(?:^|[\s,;])height\s*=\s*(\d+(?:\.\d+)?)/i', $content, $height);

                return self::size($width[1] ?? null, $height[1] ?? null);
            }
        }
        $drawing = $document->getElementsByTagNameNS(CharacterCount::SVG, 'svg')->item(0);

        return $drawing === null ? null : self::sizeOf($drawing);
    }

    /** @return array{float, float}|null */
    private static function sizeOf(Element $svg): ?array
    {
        $box = preg_split('/[\s,]+/', trim($svg->getAttribute('viewBox') ?? '')) ?: [];
        $side = static fn(string $name): ?string => preg_match('/^\s*(\d+(?:\.\d+)?)(?:px)?\s*$/D', $svg->getAttribute($name) ?? '', $match) === 1 ? $match[1] : null;

        return self::size($box[2] ?? null, $box[3] ?? null) ?? self::size($side('width'), $side('height'));
    }

    /** @return array{float, float}|null */
    private static function size(?string $width, ?string $height): ?array
    {
        return is_numeric($width) && is_numeric($height) && $width > 0 && $height > 0 && $width <= 100_000 && $height <= 100_000 ? [(float) $width, (float) $height] : null;
    }


    private static function trimmed(string $text): string
    {
        return trim($text, " \t\n\r\f");
    }

    private static function escaped(string $text): string
    {
        return str_replace("\r", '&#13;', htmlspecialchars($text, ENT_NOQUOTES | ENT_XML1, 'UTF-8'));
    }

    /** White space in a value would become a space when it is read back. */
    private static function quoted(string $name, string $value): string
    {
        return ' ' . $name . '="' . str_replace(["\t", "\n", "\r"], ['&#9;', '&#10;', '&#13;'], htmlspecialchars(Markup::clean($value), ENT_COMPAT | ENT_XML1, 'UTF-8')) . '"';
    }
}
