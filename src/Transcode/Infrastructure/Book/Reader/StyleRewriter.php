<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Book\Reader;

use Closure;

/**
 * Writes the styles of a book anew from their tokens. An address survives where it names a file of the book,
 * and a function only when it is known to fetch nothing, so no way to write an address that this class does
 * not know can pass. Lengths, breaks and the names of EPUB's own properties become what the clients lay out.
 */
final class StyleRewriter
{
    /** At-rules that hold rules or declarations. All others are left out, `@page` among them. */
    private const array BLOCKS = [
        'media', 'supports', 'container', 'scope', 'layer', 'starting-style', 'keyframes', '-webkit-keyframes', 'font-face', 'counter-style', 'property',
        'font-palette-values', 'font-feature-values', 'styleset', 'stylistic', 'swash', 'ornaments', 'annotation', 'character-variant',
    ];

    private const array NAMESPACES = [
        CharacterCount::XHTML, CharacterCount::SVG, CharacterCount::MATHML, 'http://www.idpf.org/2007/ops', 'http://www.w3.org/1999/xlink', 'http://www.w3.org/XML/1998/namespace',
    ];

    private const string FUNCTIONS = '/^(?:
        calc|min|max|clamp|round|mod|rem|a?(?:sin|cos|tan)|atan2|pow|sqrt|hypot|log|exp|abs|sign|var|env|counters?|symbols
        |rgba?|hsla?|hwb|(?:ok)?(?:lab|lch)|color|color-mix|light-dark|device-cmyk|contrast-color
        |(?:-webkit-|-moz-)?(?:repeating-)?(?:linear|radial|conic)-gradient|-webkit-gradient|color-stop|from|to|(?:-webkit-)?cross-fade
        |matrix(?:3d)?|(?:translate|scale|rotate)(?:x|y|z|3d)?|skew[xy]?|perspective|cubic-bezier|steps|linear
        |blur|brightness|contrast|drop-shadow|grayscale|hue-rotate|invert|opacity|saturate|sepia
        |rect|inset|xywh|circle|ellipse|polygon|path|shape|ray|minmax|repeat|fit-content|format|tech|local
        |styleset|stylistic|swash|ornaments|annotation|character-variant
    )$/xiD';

    /** In a condition or a selector nothing is fetched, but nobody needs an address there either. */
    private const string FETCHING = '/^(?:url|src|image|-?\w*-?image-set|element|-moz-element|paint)$/iD';

    /** The names that EPUB and older engines give the properties for languages, without their prefix. */
    private const string PREFIXED = '/^-(?:epub|webkit)-(writing-mode|text-orientation|text-combine(?:-horizontal)?|text-emphasis(?:-\w+)?|hyphens|word-break|line-break|ruby-position|text-align-last|text-underline-position|text-transform)$/D';

    private const array RENAMED = [
        'text-combine' => 'text-combine-upright', 'text-combine-horizontal' => 'text-combine-upright',
        'page-break-before' => 'break-before', 'page-break-after' => 'break-after', 'page-break-inside' => 'break-inside',
    ];

    private const array RENAMED_VALUES = [
        'text-combine-upright' => ['horizontal' => 'all'],
        'text-orientation' => ['vertical-right' => 'mixed', 'rotate-normal' => 'mixed', 'sideways-right' => 'sideways', 'rotate-right' => 'sideways'],
        'text-transform' => ['-epub-fullwidth' => 'full-width'],
        'break-before' => self::BREAKS,
        'break-after' => self::BREAKS,
        'break-inside' => ['avoid-page' => 'avoid-column'],
    ];

    private const array BREAKS = [
        'always' => 'column', 'page' => 'column', 'left' => 'column', 'right' => 'column', 'recto' => 'column', 'verso' => 'column', 'avoid-page' => 'avoid-column',
    ];

    /** They run code in the browsers that know them. */
    private const array REMOVED = ['behavior', '-ms-behavior', '-moz-binding'];

    private const array TEXT_SIZES = ['font-size', 'line-height', 'font'];

    /** Values that take the size from the parent, which is the root for the body. */
    private const array RESETS = ['inherit', 'unset', 'initial', 'revert', 'revert-layer'];

    private const int MAX_DEPTH = 32;

    /** The size of the root as a multiple of 16 pixels, once a sheet that sets one was read. */
    public private(set) ?float $rootSize = null;

    /** @var array<string, string> the `@namespace` rules, which have to stand before all others */
    public private(set) array $namespaces = [];

    /** @var list<array{selectors: list<string>, ids: list<string>}> the parts of drawings that the rules name, and for which elements */
    public private(set) array $parts = [];

    /** @var list<string> the selectors of the rules that set a direction */
    public private(set) array $directed = [];

    /** @var list<StyleToken> */
    private array $tokens = [];

    /** @var array<int, int> the end of what each function and bracket opens */
    private array $ends = [];

    /** For the place of the size of the text: all of a function that computes it. */
    private const int EVERYWHERE = -1;

    /** @var array<int, true> the closing brackets that close one */
    private array $closing = [];

    private int $depth = 0;

    private bool $isInKeyframes = false;

    private bool $isAddressMissing = false;

    /**
     * @param Closure(string, bool): ?string         $address the address of a picture, or else a font, as the rewritten style names it
     * @param (Closure(string): ?StyleRewriter)|null $import  the rewriter that has read the sheet of this address, with its result
     */
    public function __construct(
        private readonly Closure $address,
        private readonly StyleLengths $lengths = new StyleLengths(),
        private readonly ?Closure $import = null,
        public private(set) string $css = '',
    ) {
    }

    /** Reads a sheet; `$css`, `$rootSize` and `$namespaces` hold what came of it. */
    public function sheet(string $css): self
    {
        $this->read($css);
        $this->css = $this->contents(0, count($this->tokens), StyleSubject::Other, isSheet: true);

        return $this;
    }

    /** The declarations of a `style` attribute. */
    public function declarations(string $css, StyleSubject $subject = StyleSubject::Other): string
    {
        $this->read($css);

        return $this->contents(0, count($this->tokens), $subject);
    }

    /** The value of an attribute that a browser reads as that of a property, as many of SVG are. */
    public function attribute(string $value): ?string
    {
        $this->read($value);
        $this->isAddressMissing = false;
        $rewritten = $this->value(0, count($this->tokens), '');

        return $this->isAddressMissing ? null : $rewritten;
    }

    public function condition(string $media): ?string
    {
        $this->read($media);

        return $this->prelude(0, count($this->tokens));
    }

    private function read(string $css): void
    {
        $this->tokens = StyleTokenizer::read($css);
        [$this->ends, $this->closing, $open] = [[], [], []];
        foreach ($this->tokens as $index => $token) {
            if ($token->kind === StyleTokenKind::Function || $token->kind === StyleTokenKind::Open) {
                $this->ends[$index] = count($this->tokens);
                $open[] = $index;
            } elseif ($token->kind === StyleTokenKind::Close && $open !== []) {
                $opening = $this->tokens[array_last($open)];
                $isClosed = $token->value === match ($opening->value) {
                    '[' => $opening->kind === StyleTokenKind::Open ? ']' : ')',
                    '{' => $opening->kind === StyleTokenKind::Open ? '}' : ')',
                    default => ')',
                };
                if ($isClosed) {
                    $this->ends[array_pop($open)] = $index;
                    $this->closing[$index] = true;
                }
            }
        }
    }

    /**
     * The rules and declarations of a sheet or a block.
     *
     * @param bool $isInRule whether a rule with selectors holds the block, however far above
     */
    private function contents(int $from, int $to, StyleSubject $subject, bool $isSheet = false, bool $isConditional = false, bool $isInRule = false): string
    {
        if (++$this->depth > self::MAX_DEPTH) {
            --$this->depth;

            return '';
        }
        $css = '';
        $mayImport = $isSheet;
        for ($at = $from; $at < $to;) {
            $token = $this->tokens[$at];
            if ($token->kind === StyleTokenKind::Space || $token->kind === StyleTokenKind::Comment || $token->kind === StyleTokenKind::HtmlComment
                || $token->kind === StyleTokenKind::Semicolon || $token->kind === StyleTokenKind::Close
            ) {
                ++$at;
                continue;
            }
            [$end, $block] = $this->construct($at, $to);
            if ($token->kind === StyleTokenKind::AtKeyword) {
                $name = strtolower($token->value);
                $css .= $this->atRule($name, $at + 1, $block ?? $end, $block, $subject, $mayImport, $isConditional, $isInRule);
                $mayImport = $mayImport && ($name === 'import' || $name === 'charset' || ($name === 'layer' && $block === null));
            } elseif ($block !== null) {
                $css .= $this->rule($at, $block, $isConditional, $isInRule);
                $mayImport = false;
            } elseif (!$isSheet) {
                $css .= $this->declaration($at, $end, $subject, $isConditional);
            }
            $at = ($block === null ? $end : $this->ends[$block]) + 1;
        }
        --$this->depth;

        return $css;
    }

    /**
     * Where a declaration or a rule without a block ends, or where its block begins.
     *
     * @return array{int, ?int}
     */
    private function construct(int $from, int $to): array
    {
        $isCustomProperty = str_starts_with($this->tokens[$from]->value, '--') && $this->tokens[$from]->kind === StyleTokenKind::Ident;
        for ($at = $from; $at < $to; ++$at) {
            $token = $this->tokens[$at];
            if ($token->kind === StyleTokenKind::Semicolon) {
                return [$at, null];
            }
            if ($token->is(StyleTokenKind::Open, '{') && !$isCustomProperty) {
                return [$at, $at];
            }
            $at = min($this->ends[$at] ?? $at, $to);
        }

        return [$to, null];
    }

    private function atRule(string $name, int $from, int $to, ?int $block, StyleSubject $subject, bool $mayImport, bool $isConditional, bool $isInRule): string
    {
        if ($name === 'import') {
            return $mayImport && $block === null ? $this->imported($from, $to) : '';
        }
        if ($name === 'namespace' && $block === null) {
            $this->declareNamespace($from, $to);

            return '';
        }
        $prelude = $this->prelude($from, $to);
        if ($prelude === null || !in_array($name, self::BLOCKS, true)) {
            return '';
        }
        $head = '@' . $name . ($prelude === '' ? '' : ' ' . $prelude);
        if ($block === null) {
            return $name === 'layer' && $prelude !== '' ? $head . ';' : '';
        }
        if ($name === 'property' && StyleTokenizer::parts(array_slice($this->tokens, $block, $this->ends[$block] - $block)) !== []) {
            // Every element would have the part that it names.
            return '';
        }
        $outer = $this->isInKeyframes;
        $this->isInKeyframes = $outer || str_ends_with($name, 'keyframes');
        $contents = $this->contents($block + 1, $this->ends[$block], $subject, isConditional: $isConditional || $name !== 'layer', isInRule: $isInRule);
        $this->isInKeyframes = $outer;

        return $contents === '' && $name !== 'layer' ? '' : $head . '{' . $contents . '}';
    }

    /** The sheet that an `@import` names, in the conditions that it names. */
    private function imported(int $from, int $to): string
    {
        [$address, $at] = $this->addressAt($from, $to);
        $sheet = $address === null || $this->import === null ? null : ($this->import)($address);
        if ($sheet === null) {
            return '';
        }
        $wrappers = [];
        $token = $this->tokens[$at] ?? null;
        if ($at < $to && $token?->kind === StyleTokenKind::Ident && strtolower($token->value) === 'layer') {
            $wrappers[] = '@layer';
            $at = $this->pastSpace($at + 1, $to);
        }
        while ($at < $to && $this->tokens[$at]->kind === StyleTokenKind::Function && in_array($name = strtolower($this->tokens[$at]->value), ['layer', 'supports'], true)) {
            $condition = $this->prelude($at + 1, $this->ends[$at]);
            if ($condition === null) {
                return '';
            }
            $wrappers[] = $name === 'layer' ? '@layer ' . $condition : '@supports (' . $condition . ')';
            $at = $this->pastSpace($this->ends[$at] + 1, $to);
        }
        $media = $this->prelude(min($at, $to), $to);
        if ($media === null) {
            return '';
        }
        if ($media !== '') {
            $wrappers[] = '@media ' . $media;
        }
        $this->namespaces = $sheet->namespaces + $this->namespaces;
        $this->parts = [...$this->parts, ...$sheet->parts];
        $this->directed = [...$this->directed, ...$sheet->directed];
        if ($wrappers === []) {
            $this->rootSize = $sheet->rootSize ?? $this->rootSize;
        }

        return array_reduce(array_reverse($wrappers), static fn(string $css, string $wrapper): string => $wrapper . '{' . $css . '}', $sheet->css);
    }

    private function declareNamespace(int $from, int $to): void
    {
        $at = $this->pastSpace($from, $to);
        $prefix = '';
        if ($at < $to && $this->tokens[$at]->kind === StyleTokenKind::Ident) {
            $prefix = $this->tokens[$at]->css() . ' ';
            ++$at;
        }
        [$name] = $this->addressAt($at, $to);
        if ($name !== null && in_array($name, self::NAMESPACES, true)) {
            $this->namespaces[$prefix] = '@namespace ' . $prefix . StyleToken::string($name) . ';';
        }
    }

    /**
     * A string or an address, and where the next token stands that is no space.
     *
     * @return array{?string, int}
     */
    private function addressAt(int $from, int $to): array
    {
        $at = $this->pastSpace($from, $to);
        $token = $at < $to ? $this->tokens[$at] : null;
        if ($token?->kind === StyleTokenKind::String || $token?->kind === StyleTokenKind::Url) {
            return [$token->value, $this->pastSpace($at + 1, $to)];
        }
        if ($token?->kind === StyleTokenKind::Function && strtolower($token->value) === 'url') {
            $string = $this->tokens[$this->pastSpace($at + 1, $this->ends[$at])] ?? null;

            return [$string?->kind === StyleTokenKind::String ? $string->value : null, $this->pastSpace($this->ends[$at] + 1, $to)];
        }

        return [null, $at];
    }

    private function pastSpace(int $at, int $to): int
    {
        while ($at < $to && ($this->tokens[$at]->kind === StyleTokenKind::Space || $this->tokens[$at]->kind === StyleTokenKind::Comment)) {
            ++$at;
        }

        return $at;
    }

    /** Selectors or a condition; null for what no browser would accept or what holds an address. */
    private function prelude(int $from, int $to): ?string
    {
        $css = '';
        for ($at = $from; $at < $to; ++$at) {
            $token = $this->tokens[$at];
            $isRefused = match ($token->kind) {
                StyleTokenKind::Broken, StyleTokenKind::Url, StyleTokenKind::Semicolon, StyleTokenKind::AtKeyword, StyleTokenKind::HtmlComment => true,
                StyleTokenKind::Open => $token->value === '{',
                StyleTokenKind::Close => !isset($this->closing[$at]),
                StyleTokenKind::Function => preg_match(self::FETCHING, $token->value) === 1,
                default => false,
            };
            if ($isRefused) {
                return null;
            }
            $css .= $token->css();
        }

        return trim($css, ' ');
    }

    /** Splits the selectors by their subjects, whose sizes are written in different ways, but not in a rule in a rule: the work would grow with each level. */
    private function rule(int $from, int $block, bool $isConditional, bool $isInRule): string
    {
        $selectors = [];
        for ($at = $from; $at <= $block; $at = $end + 1) {
            for ($end = $at; $end < $block && $this->tokens[$end]->kind !== StyleTokenKind::Comma; ++$end) {
                $end = min($this->ends[$end] ?? $end, $block);
            }
            $selector = $this->prelude($at, min($end, $block));
            if ($selector === null || $selector === '') {
                return '';
            }
            $selectors[StyleSubject::of($selector)->name][] = $selector;
        }
        $all = array_merge(...array_values($selectors));
        $tokens = array_slice($this->tokens, $block, $this->ends[$block] - $block);
        $this->nameParts($all, $tokens, $isInRule);
        if (array_any($tokens, static fn(StyleToken $token): bool => $token->kind === StyleTokenKind::Ident && strtolower($token->value) === 'direction')) {
            $this->directed = [...$this->directed, ...$all];
        }
        $hasRoot = isset($selectors[StyleSubject::Root->name]);
        if ($isInRule || (!$hasRoot && $this->lengths->root === 1.0)) {
            $selectors = [StyleSubject::Other->name => array_merge(...array_values($selectors))];
        }
        $css = '';
        foreach (StyleSubject::cases() as $subject) {
            $styled = $selectors[$subject->name] ?? [];
            $contents = $styled === [] ? '' : $this->contents($block + 1, $this->ends[$block], $subject, isConditional: $isConditional, isInRule: true);
            $css .= $contents === '' ? '' : implode(',', $styled) . '{' . $contents . '}';
        }

        return $css;
    }

    /**
     * @param list<string>     $selectors
     * @param list<StyleToken> $block
     */
    private function nameParts(array $selectors, array $block, bool $isInRule): void
    {
        $ids = StyleTokenizer::parts($block);
        if ($ids === []) {
            return;
        }
        // A movement, a rule in a rule and a property of the book's own reach elements that the selectors do not name.
        $isForAll = $isInRule || $this->isInKeyframes
            || array_any($block, static fn(StyleToken $token): bool => $token->kind === StyleTokenKind::Ident && str_starts_with($token->value, '--'));
        $this->parts[] = ['selectors' => $isForAll ? ['*'] : $selectors, 'ids' => $ids];
    }

    private function declaration(int $from, int $to, StyleSubject $subject, bool $isConditional): string
    {
        $token = $this->tokens[$from];
        $colon = $this->pastSpace($from + 1, $to);
        if ($token->kind !== StyleTokenKind::Ident || $colon >= $to || $this->tokens[$colon]->kind !== StyleTokenKind::Colon) {
            return '';
        }
        $isCustom = str_starts_with($token->value, '--');
        $written = $isCustom ? $token->value : strtolower($token->value);
        $name = preg_match(self::PREFIXED, $written, $match) === 1 ? $match[1] : $written;
        $name = self::RENAMED[$name] ?? $name;
        if (in_array($name, self::REMOVED, true)) {
            return '';
        }
        $first = $this->pastSpace($colon + 1, $to);
        $size = $name === 'font-size' ? $first : ($name === 'font' ? $this->sizeOfFont($first, $to) : null);
        if (($name === 'font' || $name === 'font-size') && $first < $to && in_array(strtolower($this->tokens[$first]->value), self::RESETS, true)) {
            return $this->resetSize($name, $first, $to, $subject, $isConditional);
        }
        if ($subject === StyleSubject::Root && $size !== null && $size < $to) {
            $this->rootSize = $isConditional ? $this->rootSize : StyleLengths::multiple($this->tokens[$size]) ?? $this->rootSize;
            if ($name === 'font-size') {
                return '';
            }
        }
        $value = $name === 'src' ? $this->sources($first, $to) : $this->value($first, $to, $name, $size, $subject);
        $value = $value === null ? null : trim($value, ' ');

        if ($value !== null && ($name === 'break-before' || $name === 'break-after') && preg_match('/^column\b/i', $value) === 1) {
            // Firefox drops `column` here and keeps `page`, which the engine of the clients then carries out itself.
            return $name . ':page' . substr($value, strlen('column')) . ';' . $name . ':' . $value . ';';
        }

        // A custom property can be empty.
        return $value === null || ($value === '' && !$isCustom) ? '' : new StyleToken(StyleTokenKind::Ident, $name)->css() . ':' . $value . ';';
    }

    /** The size of the text goes back to that of the parent, which for the body is the root, or to that of the browser. */
    private function resetSize(string $name, int $first, int $to, StyleSubject $subject, bool $isConditional): string
    {
        if ($subject === StyleSubject::Root) {
            $this->rootSize = $isConditional ? $this->rootSize : 1.0;
        }
        $value = trim((string) $this->value($first, $to, $name), ' ');
        $size = match (true) {
            $subject === StyleSubject::Root => null,
            $this->tokens[$first]->value === 'initial' => '1rem',
            $subject === StyleSubject::Body && $this->lengths->root !== 1.0 => StyleLengths::number($this->lengths->root) . 'em',
            default => null,
        };
        $important = str_contains($value, '!') ? ' !important' : '';

        return match (true) {
            $value === '', $name === 'font-size' && $subject === StyleSubject::Root => '',
            $size === null => $name . ':' . $value . ';',
            default => ($name === 'font' ? 'font:' . $value . ';' : '') . 'font-size:' . $size . $important . ';',
        };
    }

    /** Where the size stands among the values of `font`: it is the first one that can be a size. */
    private function sizeOfFont(int $from, int $to): ?int
    {
        for ($at = $from; $at < $to; $at = ($this->ends[$at] ?? $at) + 1) {
            $token = $this->tokens[$at];
            $isSize = $token->kind === StyleTokenKind::Dimension || $token->kind === StyleTokenKind::Percentage || $token->kind === StyleTokenKind::Function
                || ($token->kind === StyleTokenKind::Ident && StyleLengths::named($token->value) !== null);
            if ($isSize) {
                return $at;
            }
        }

        return null;
    }

    /** The places of a font. A browser takes the first that it can use, so one that is gone leaves the others. */
    private function sources(int $from, int $to): ?string
    {
        $sources = [];
        for ($at = $from; $at < $to; $at = $end + 1) {
            for ($end = $at; $end < $to && $this->tokens[$end]->kind !== StyleTokenKind::Comma; ++$end) {
                $end = min($this->ends[$end] ?? $end, $to);
            }
            $this->isAddressMissing = false;
            $source = $this->value($at, min($end, $to), 'src');
            if ($source !== null && !$this->isAddressMissing) {
                $sources[] = trim($source, ' ');
            }
        }

        return $sources === [] ? null : implode(',', $sources);
    }

    /**
     * Null when the value holds something that is not allowed, which leaves the whole declaration out.
     *
     * @phpstan-impure
     *
     * @param int|null $size where the size of the text stands
     */
    private function value(int $from, int $to, string $property, ?int $size = null, StyleSubject $subject = StyleSubject::Other): ?string
    {
        $isTextSize = in_array($property, self::TEXT_SIZES, true);
        $sizeSubject = static fn(int $at): StyleSubject => $at === $size || $size === self::EVERYWHERE ? $subject : StyleSubject::Other;
        $css = '';
        for ($at = $from; $at < $to; ++$at) {
            $token = $this->tokens[$at];
            $part = match ($token->kind) {
                StyleTokenKind::Broken, StyleTokenKind::AtKeyword, StyleTokenKind::HtmlComment, StyleTokenKind::Semicolon => null,
                StyleTokenKind::Open => $token->value === '{' ? null : '(',
                StyleTokenKind::Close => null,
                StyleTokenKind::Url => $this->file($token->value, $property),
                StyleTokenKind::Ident => $at === $size ? StyleLengths::named($token->value) ?? $token->css() : $this->word($token, $property),
                StyleTokenKind::Dimension, StyleTokenKind::Percentage => $this->length($token, $isTextSize, $sizeSubject($at)),
                default => $token->css(),
            };
            if ($token->kind === StyleTokenKind::Function || ($token->kind === StyleTokenKind::Open && $part !== null)) {
                $end = min($this->ends[$at], $to);
                $part = $token->kind === StyleTokenKind::Function
                    ? $this->call($token, $at + 1, $end, $property, $sizeSubject($at))
                    : $this->bracket($token->value, $at + 1, $end, $property);
                $at = $end;
            }
            if ($part === null) {
                return null;
            }
            $css .= $part;
        }

        return $css;
    }

    private function word(StyleToken $token, string $property): string
    {
        return self::RENAMED_VALUES[$property][strtolower($token->value)] ?? $token->css();
    }

    private function length(StyleToken $token, bool $isTextSize, StyleSubject $subject): string
    {
        $isRelative = $token->kind === StyleTokenKind::Percentage || strtolower($token->unit) === 'em';

        return match (true) {
            // The client sets the size of the root, so this one only completes the shorthand.
            $subject === StyleSubject::Root => '1rem',
            $subject === StyleSubject::Body && $isRelative && $this->lengths->root !== 1.0 => $this->lengths->ofRoot($token),
            $token->kind === StyleTokenKind::Percentage => $token->css(),
            default => $this->lengths->dimension($token, $isTextSize),
        };
    }

    private function bracket(string $open, int $from, int $to, string $property): ?string
    {
        $inner = $this->value($from, $to, $property);

        return $inner === null ? null : $open . $inner . ($open === '[' ? ']' : ')');
    }

    private function call(StyleToken $function, int $from, int $to, string $property, StyleSubject $subject): ?string
    {
        $name = strtolower($function->value);
        if ($name === 'url') {
            $string = $this->tokens[$this->pastSpace($from, $to)] ?? null;

            return $string?->kind === StyleTokenKind::String ? $this->file($string->value, $property) : null;
        }
        if ($name === 'attr' ? !$this->isPlainAttribute($from, $to) : preg_match(self::FUNCTIONS, $name) !== 1) {
            return null;
        }
        if ($subject === StyleSubject::Root) {
            return '1rem';
        }
        $inner = $this->value($from, $to, $property, $subject === StyleSubject::Body ? self::EVERYWHERE : null, $subject);

        // Chromium crashes on a shape of light-dark() that has no picture, which an address outside of the book would leave.
        return $inner === null || ($name === 'light-dark' && preg_match('/\bnone\b/i', $inner) === 1) ? null : $function->css() . $inner . ')';
    }

    /** `attr()` can also read an address from an attribute, when a type follows the name. */
    private function isPlainAttribute(int $from, int $to): bool
    {
        $at = $this->pastSpace($from, $to);
        while ($at < $to && ($this->tokens[$at]->kind === StyleTokenKind::Ident || $this->tokens[$at]->is(StyleTokenKind::Delimiter, '|'))) {
            ++$at;
        }
        $at = $this->pastSpace($at, $to);

        return $at >= $to || $this->tokens[$at]->kind === StyleTokenKind::Comma;
    }

    private function file(string $address, string $property): string
    {
        // A part of the same document, such as a gradient of a drawing.
        if (preg_match('/^#[\p{L}\p{N}_.:-]+$/uD', $address) === 1) {
            return 'url(' . StyleToken::string($address) . ')';
        }
        $file = ($this->address)($address, $property === 'src');
        $this->isAddressMissing = $this->isAddressMissing || $file === null;

        return $file === null ? 'none' : 'url(' . StyleToken::string($file) . ')';
    }
}
