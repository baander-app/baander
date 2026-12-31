<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Book\Reader;

use App\Transcode\Infrastructure\Book\ReaderOutcome;

/** The style sheets of a book, each rewritten once for each size of the root that a section has. */
final class Styles
{
    public const string FOLDER = 's';

    private const int MAX_IMPORTS_DEEP = 8;

    /** Sheets that import one another can grow by a power, and short values by a factor. */
    private const int MAX_SHEET_BYTES = 8 * 1024 ** 2;
    private const int MAX_BYTES = 64 * 1024 ** 2;

    /** @var array<string, StyleRewriter> by the lengths, the way to the top and the name */
    private array $sheets = [];

    /** @var array<string, string> the name in the prepared form, by the root's size and the name */
    private array $names = [];

    /** @var array<string, string> what became of a `style` attribute; books repeat the same few */
    private array $attributes = [];

    /** @var list<string> the sheets that are being read, each imported by the one before */
    private array $reading = [];

    private int $bytes = 0;

    /** @param string|null $directory null to write nothing */
    public function __construct(private readonly Files $files, private readonly Resources $resources, private readonly ?string $directory)
    {
    }

    /** The name in the archive of the sheet that an address means. */
    public function find(string $address, string $base): ?string
    {
        return $this->files->find(Address::of($address, $base));
    }

    /** The size that a sheet gives the root, as a multiple of 16 pixels. */
    public function rootSize(string $file): ?float
    {
        return $this->read($file, new StyleLengths())?->rootSize;
    }

    /** @return list<array{selectors: list<string>, ids: list<string>}> what the sheet names of the drawings in a document */
    public function parts(string $file): array
    {
        return $this->read($file, new StyleLengths())->parts ?? [];
    }

    /** @return list<string> the selectors for which the sheet sets a direction */
    public function directed(string $file): array
    {
        return $this->read($file, new StyleLengths())->directed ?? [];
    }

    /** The name of the rewritten sheet in the prepared form; null for one that is gone. */
    public function name(string $file, float $root): ?string
    {
        $key = $root . ' ' . $file;
        if (!isset($this->names[$key])) {
            $sheet = $this->read($file, new StyleLengths($root));
            if ($sheet === null) {
                return null;
            }
            $this->names[$key] = self::FOLDER . '/' . (count($this->names) + 1) . '.css';
            $css = implode('', $sheet->namespaces) . $sheet->css;
            $this->bytes += strlen($css);
            if ($this->bytes > self::MAX_BYTES) {
                throw new UnreadableBookException(ReaderOutcome::LimitReached, 'the styles are too large');
            }
            if ($this->directory !== null) {
                Output::write($this->directory . '/' . $this->names[$key], $css);
            }
        }

        return $this->names[$key];
    }

    /**
     * A sheet that stands in a document.
     *
     * @param string $toRoot from the file that the sheet will stand in to the top of the prepared form
     */
    public function embedded(string $css, string $base, StyleLengths $lengths, string $toRoot = ''): StyleRewriter
    {
        return $this->rewriter($base, $lengths, $toRoot)->sheet($css);
    }

    public function attribute(string $css, string $base, StyleLengths $lengths, StyleSubject $subject = StyleSubject::Other, string $toRoot = ''): string
    {
        // The folder decides what a relative address in it means.
        $key = hash('xxh128', implode("\0", [$css, dirname($base), $lengths->root, (int) $lengths->isDrawing, $subject->name, $toRoot]));

        return $this->attributes[$key] ??= $this->rewriter($base, $lengths, $toRoot)->declarations($css, $subject);
    }

    /** The condition of a `media` attribute; null for one that cannot be read. */
    public function condition(string $media): ?string
    {
        return $this->rewriter('', new StyleLengths(), '')->condition($media);
    }

    /** The value of an attribute that stands for a property. */
    public function value(string $css, string $base, string $toRoot = ''): ?string
    {
        return $this->rewriter($base, new StyleLengths(isDrawing: true), $toRoot)->attribute($css);
    }

    /** @param string $toRoot as for embedded(), into which a sheet can import this one */
    private function read(string $file, StyleLengths $lengths, string $toRoot = '../'): ?StyleRewriter
    {
        $key = implode(' ', [$lengths->root, (int) $lengths->isDrawing, $toRoot, $file]);
        if (!isset($this->sheets[$key])) {
            if (in_array($file, $this->reading, true) || count($this->reading) >= self::MAX_IMPORTS_DEEP || !$this->files->isText($file)) {
                return null;
            }
            $this->reading[] = $file;
            $text = (string) $this->files->text($file);
            $declared = preg_match('/^@charset "([^"]{1,40})";/', $text, $match) === 1 ? $match[1] : 'UTF-8';
            $sheet = $this->rewriter($file, $lengths, $toRoot)->sheet(Markup::utf8($text, $declared));
            array_pop($this->reading);
            if (strlen($sheet->css) > self::MAX_SHEET_BYTES) {
                throw new UnreadableBookException(ReaderOutcome::LimitReached, 'a style sheet is too large');
            }
            $this->sheets[$key] = $sheet;
        }

        return $this->sheets[$key];
    }

    private function rewriter(string $base, StyleLengths $lengths, string $toRoot): StyleRewriter
    {
        return new StyleRewriter(
            function (string $address, bool $isFont) use ($base, $toRoot): ?string {
                $name = $this->resources->name($address, $base, $isFont);

                return $name === null ? null : $toRoot . $name;
            },
            $lengths,
            function (string $address) use ($base, $lengths, $toRoot): ?StyleRewriter {
                $file = $this->find($address, $base);

                return $file === null ? null : $this->read($file, $lengths, $toRoot);
            },
        );
    }
}
