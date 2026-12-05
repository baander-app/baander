<?php

declare(strict_types=1);

namespace Baander\DevWebsite\Tests;

use Baander\DevWebsite\Content\TableColumns;
use PHPUnit\Framework\TestCase;

final class TableColumnsTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        // The synthetic faces: a thousand units to the em, where a body glyph advances five
        // hundred units, strong emphasis seven hundred, a header cell six hundred, the mono face
        // six hundred throughout, M one thousand, and a space a quarter of the em.
        $body = [32 => 250];
        $strong = [32 => 350];
        $header = [32 => 300];
        $mono = [32 => 300];
        foreach (range(33, 126) as $code) {
            $body[$code] = 500;
            $strong[$code] = 700;
            $header[$code] = 600;
            $mono[$code] = 600;
        }
        $body[77] = 1000;
        $this->root = sys_get_temp_dir() . '/baander-table-columns-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/ui/site/scripts', 0700, true);
        file_put_contents(
            $this->root . '/ui/site/scripts/font-metrics.json',
            json_encode([
                'ui' => ['unitsPerEm' => 1000, 'weights' => ['400' => $body, '600' => $strong, '700' => $header]],
                'mono' => ['unitsPerEm' => 1000, 'weights' => ['400' => $mono, '600' => $mono, '700' => $mono]],
            ]),
        );
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    private function columns(): TableColumns
    {
        return TableColumns::load($this->root);
    }

    public function testATableWhoseColumnsFitKeepsTheWidthEachColumnNeeds(): void
    {
        $html = '<table><thead><tr><th>Short</th><th>Also short</th></tr></thead>'
            . '<tbody><tr><td>MMMMMMMMMM</td><td>MMMMMMMMMMMMMMMMMMMMMMMMMMMMMM</td></tr></tbody></table>';
        // Ten M glyphs at fourteen pixels plus the cell padding, then thirty: both fit the
        // article beside the other, so each column keeps its own content width.
        self::assertStringStartsWith(
            '<table class="fixed-columns"><colgroup><col style="width:172px"><col style="width:452px"></colgroup>',
            $this->columns()->fix($html),
        );
    }

    public function testATableTooNarrowForItsColumnsSharesTheSpaceBeyondTheMinimums(): void
    {
        $html = '<table><thead><tr><th>A</th><th>B</th></tr></thead>'
            . '<tbody><tr><td>MMMMMMMMMM</td><td>' . str_repeat('M', 100) . '</td></tr></tbody></table>';
        // The columns ask for 172 and 1432 pixels, so the 472 pixels beyond the two 144 floors
        // are shared by how far each column exceeds its floor, twenty-eight against 1288.
        self::assertStringStartsWith(
            '<table class="fixed-columns"><colgroup><col style="width:154px"><col style="width:606px"></colgroup>',
            $this->columns()->fix($html),
        );
    }

    public function testATableThatCannotHoldItsMinimumsKeepsThemAndScrolls(): void
    {
        $html = '<table><thead><tr><th>A</th><th>B</th><th>C</th><th>D</th><th>E</th><th>F</th></tr></thead></table>';
        self::assertStringStartsWith(
            '<table class="fixed-columns"><colgroup><col style="width:144px"><col style="width:144px">'
            . '<col style="width:144px"><col style="width:144px"><col style="width:144px"><col style="width:144px"></colgroup>',
            $this->columns()->fix($html),
        );
    }

    public function testInlineCodeMeasuresInTheMonoFaceAndCarriesItsOwnPadding(): void
    {
        $html = '<table><tbody><tr><td><code>' . str_repeat('M', 20) . '</code> tail</td></tr></tbody></table>';
        // Twenty mono glyphs at thirteen pixels, the code span's own eight pixels, one collapsed
        // space, four body glyphs, then the cell padding.
        self::assertStringStartsWith(
            '<table class="fixed-columns"><colgroup><col style="width:228px"></colgroup>',
            $this->columns()->fix($html),
        );
    }

    public function testStrongEmphasisMeasuresAtItsOwnWeightAndHeaderCellsAtTheirs(): void
    {
        $strong = '<table><tbody><tr><td><strong>' . str_repeat('M', 18) . '</strong></td></tr></tbody></table>';
        self::assertStringStartsWith(
            '<table class="fixed-columns"><colgroup><col style="width:208px"></colgroup>',
            $this->columns()->fix($strong),
        );
        // The same letters in a header cell render at weight seven hundred, six units a glyph.
        $header = '<table><thead><tr><th>' . str_repeat('M', 18) . '</th></tr></thead></table>';
        self::assertStringStartsWith(
            '<table class="fixed-columns"><colgroup><col style="width:183px"></colgroup>',
            $this->columns()->fix($header),
        );
    }

    public function testWhiteSpaceRunsCollapseToOneSpaceAndVanishAtTheCellEdge(): void
    {
        $separated = '<table><tbody><tr><td>MMMMMMMMMM&#32;&#32;&#10;MMMMMMMMMM</td></tr></tbody></table>';
        // Three runs of white space between the glyphs collapse to one.
        self::assertStringStartsWith(
            '<table class="fixed-columns"><colgroup><col style="width:316px"></colgroup>',
            $this->columns()->fix($separated),
        );
        $trailing = '<table><tbody><tr><td>MMMMMMMMMM&#32;&#32;</td></tr></tbody></table>';
        self::assertStringStartsWith(
            '<table class="fixed-columns"><colgroup><col style="width:172px"></colgroup>',
            $this->columns()->fix($trailing),
        );
    }

    public function testATableThatCarriesItsOwnLayoutKeepsIt(): void
    {
        foreach ([
            '<table class="ds-table"><thead><tr><th>A</th></tr></thead></table>',
            '<table><colgroup><col></colgroup><thead><tr><th>A</th></tr></thead></table>',
            '<table><thead><tr><th colspan="2">A</th></tr></thead></table>',
            '<table><thead><tr><th>A</th><th>B</th></tr></thead><tbody><tr><td>one</td></tr></tbody></table>',
        ] as $html) {
            self::assertSame($html, $this->columns()->fix($html));
        }
    }

    public function testAFragmentWithoutATablePassesThrough(): void
    {
        self::assertSame('<p>no table here</p>', $this->columns()->fix('<p>no table here</p>'));
    }
}
