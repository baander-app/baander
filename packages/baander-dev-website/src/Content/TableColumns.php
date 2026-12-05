<?php

declare(strict_types=1);

namespace Baander\DevWebsite\Content;

use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;
use Dom\Text;
use RuntimeException;

/**
 * Fixes the column widths of the manual tables a rendered page or block carries.
 *
 * The pages' tables lay their columns out from text metrics, and a paint that lands while the
 * document still streams sees only the rows parsed so far, so the widths renegotiate as the
 * remaining rows arrive and the settled geometry differs from the first painted one. This class
 * moves that negotiation to build time: it measures every cell of the finished table in the
 * faces the page ships with — the advance widths the bundled font files declare, at the sizes
 * and weights the tables' own text renders at — and pins the result in a colgroup the stylesheet
 * turns into fixed column widths. A first paint then shows the same boundaries the settled page
 * shows, and the webfont swapping in after first paint cannot move them.
 *
 * The distribution mirrors what the browser's auto layout settles on today: a column never
 * falls below the minimum the stylesheet names, each column that fits keeps the width its
 * content needs, and a table too narrow for all of them shares out the space in proportion to
 * how much each column's content exceeds that minimum.
 *
 * @phpstan-type FaceMetrics array{unitsPerEm: int, weights: array<string, array<int, float>>}
 */
final readonly class TableColumns
{
    /** The manual article's content column, the width the tables distribute. */
    private const int ARTICLE_WIDTH = 760;

    /** The column minimum the stylesheet names on every manual table cell. */
    private const int COLUMN_FLOOR = 144;

    /** The horizontal padding a table cell carries: sixteen pixels each side. */
    private const int CELL_PADDING = 32;

    /** The horizontal padding an inline code span carries beside its mono text. */
    private const int CODE_PADDING = 8;

    /** The table text's size and the mono size the stylesheet sets for code within it. */
    private const int TEXT_SIZE = 14;
    private const int MONO_SIZE = 13;

    /** The weights the tables' own text renders at: body text, strong emphasis and header cells. */
    private const string BODY_WEIGHT = '400';
    private const string STRONG_WEIGHT = '600';
    private const string HEADER_WEIGHT = '700';

    /** The widest declared glyph, whose advance stands in for a character the faces do not cover. */
    private const int WIDEST_GLYPH = 0x4d;

    /** Elements whose text sets the mono stack, as the page's stylesheet names them. */
    private const array MONO_ELEMENTS = ['code', 'kbd', 'samp', 'pre'];

    /** The class the stylesheet holds its fixed table layout behind. */
    public const string TABLE_CLASS = 'fixed-columns';

    /** @param array{ui:FaceMetrics, mono:FaceMetrics} $metrics the bundled faces' advance widths */
    public function __construct(private array $metrics) {}

    /** Reads the extracted advance widths of the bundled faces the site publishes. */
    public static function load(string $root): self
    {
        $file = $root . '/ui/site/scripts/font-metrics.json';
        $metrics = json_decode((string) file_get_contents($file), true);
        if (!is_array($metrics) || !isset($metrics['ui']['weights'][self::BODY_WEIGHT], $metrics['mono']['weights'][self::BODY_WEIGHT])) {
            throw new RuntimeException('The font metrics for the manual tables are missing; regenerate ' . $file . '.');
        }
        return new self($metrics);
    }

    /**
     * Pins the column widths of every plain table the rendered fragment carries. Tables that
     * carry a class, a colgroup of their own or spanning cells keep the layout they come with.
     */
    public function fix(string $html): string
    {
        if (!str_contains($html, '<table')) {
            return $html;
        }
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $columns = [];
        foreach ($document->querySelectorAll('table') as $table) {
            $columns[] = $this->widths($table);
        }
        $seen = 0;
        return preg_replace_callback(
            '~<table(\s[^>]*)?>~',
            function (array $match) use (&$seen, $columns): string {
                $widths = $columns[$seen++] ?? null;
                // An absent attribute group is the plain `<table>` the manual tables render as.
                if ($widths === null || ($match[1] ?? '') !== '') {
                    return $match[0];
                }
                $group = implode('', array_map(
                    static fn(int $width): string => "<col style=\"width:{$width}px\">",
                    $widths,
                ));
                return '<table class="' . self::TABLE_CLASS . "\"><colgroup>{$group}</colgroup>";
            },
            $html,
        ) ?? throw new RuntimeException('The rendered fragment could not be scanned for tables.');
    }

    /**
     * The pinned width of each column, in pixels, from the finished table's own content.
     *
     * @return list<int>|null null when the table keeps the layout it comes with
     */
    private function widths(Element $table): ?array
    {
        if ($table->hasAttribute('class') || $table->querySelector('colgroup') !== null) {
            return null;
        }
        $rows = $table->querySelectorAll('tr');
        $cells = $rows[0]?->querySelectorAll('th, td');
        if ($cells === null || $cells->length === 0) {
            return null;
        }
        $columns = $cells->length;
        $estimates = array_fill(0, $columns, (float) self::COLUMN_FLOOR);
        foreach ($rows as $row) {
            $rowCells = $row->querySelectorAll('th, td');
            if ($rowCells->length !== $columns) {
                return null;
            }
            foreach ($rowCells as $index => $cell) {
                if ($cell->hasAttribute('colspan') || $cell->hasAttribute('rowspan')) {
                    return null;
                }
                $weight = $cell->localName === 'th' ? self::HEADER_WEIGHT : self::BODY_WEIGHT;
                $estimates[$index] = max($estimates[$index], self::CELL_PADDING + $this->textWidth($cell, mono: false, weight: $weight));
            }
        }
        return $this->distribute($estimates);
    }

    /**
     * The browser's settled auto layout, reproduced from the measured content: every column at
     * least the stylesheet's minimum; when the columns fit, each keeps the width its content
     * needs; when they do not, the space beyond the minimums is shared in proportion to how much
     * each column's content exceeds its minimum — the same compromise the auto layout reaches.
     *
     * @param list<float> $estimates
     * @return list<int>
     */
    private function distribute(array $estimates): array
    {
        $count = count($estimates);
        $minimums = $count * self::COLUMN_FLOOR;
        if ($minimums >= self::ARTICLE_WIDTH) {
            // The minimums alone overfill the article, so the table keeps them and scrolls within
            // the page, exactly as the auto layout renders it today.
            return array_fill(0, $count, self::COLUMN_FLOOR);
        }
        $spans = array_map(static fn(float $estimate): float => $estimate - self::COLUMN_FLOOR, $estimates);
        if (array_sum($estimates) <= self::ARTICLE_WIDTH) {
            $widths = $estimates;
        } elseif (array_sum($spans) > 0) {
            $share = (self::ARTICLE_WIDTH - $minimums) / array_sum($spans);
            $widths = array_map(static fn(float $span): float => self::COLUMN_FLOOR + $span * $share, $spans);
        } else {
            // Content that fits every minimum leaves no span to share by, so the leftover is even.
            $widths = array_fill(0, $count, self::COLUMN_FLOOR + (self::ARTICLE_WIDTH - $minimums) / $count);
        }
        $rounded = array_map(static fn(float $width): int => (int) round($width), $widths);
        // Give the rounding residue to the widest column so the table keeps its full width.
        $widest = array_keys($rounded, max($rounded))[0];
        $rounded[$widest] += (int) round(array_sum($widths)) - array_sum($rounded);
        return $rounded;
    }

    /**
     * The width of the rendered text below the node, in pixels. The white-space collapse state
     * travels by reference so a space that ends one text run, before an element or the cell
     * edge, is kept or dropped the way the rendered cell keeps or drops it.
     */
    private function textWidth(Node $node, bool $mono, string $weight, ?bool &$pendingSpace = null): float
    {
        $width = 0.0;
        foreach ($node->childNodes as $child) {
            if ($child instanceof Text) {
                $width += $this->runWidth($child->data, $mono, $weight, $pendingSpace);
            } elseif ($child instanceof Element && !in_array($child->localName, ['script', 'style', 'template'], true)) {
                if ($child->localName === 'code' && $child->parentElement?->localName !== 'pre' && $pendingSpace === true) {
                    $width += $this->advance(' ', $mono, $weight) + self::CODE_PADDING;
                    $pendingSpace = false;
                } elseif ($child->localName === 'code' && $child->parentElement?->localName !== 'pre') {
                    $width += self::CODE_PADDING;
                }
                $childMono = $mono || in_array($child->localName, self::MONO_ELEMENTS, true);
                $childWeight = in_array($child->localName, ['strong', 'b'], true) ? self::STRONG_WEIGHT : $weight;
                $width += $this->textWidth($child, $childMono, $childWeight, $pendingSpace);
            }
        }
        return $width;
    }

    /**
     * One text run's width: the face's declared advances at the run's size and weight. Runs of
     * white space collapse to one space; a run at the cell's edge collapses to nothing, which the
     * shared pending-space state carries to the next node or drops at the end of the cell.
     */
    private function runWidth(string $text, bool $mono, string $weight, ?bool &$pendingSpace = null): float
    {
        $width = 0.0;
        foreach (mb_str_split($text) as $character) {
            if (preg_match('~\s~u', $character) === 1) {
                $pendingSpace = true;
                continue;
            }
            if ($pendingSpace === true) {
                $width += $this->advance(' ', $mono, $weight);
                $pendingSpace = false;
            }
            $width += $this->advance($character, $mono, $weight);
        }
        return $width;
    }

    /** One character's advance in the face, in pixels; the widest declared glyph stands in for
     *  a character the published faces do not cover. */
    private function advance(string $character, bool $mono, string $weight): float
    {
        $face = $this->metrics[$mono ? 'mono' : 'ui'];
        $advances = $face['weights'][$weight] ?? throw new RuntimeException("The font metrics carry no weight $weight.");
        $code = mb_ord($character);
        return ($advances[$code] ?? $advances[self::WIDEST_GLYPH]) * ($mono ? self::MONO_SIZE : self::TEXT_SIZE) / $face['unitsPerEm'];
    }
}
