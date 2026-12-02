<?php

declare(strict_types=1);

namespace Baander\DevQualification\Fixtures\Media;

/**
 * A TrueType font of straight-line outlines, without hinting, kerning or composite
 * glyphs. Derived values (bounding boxes, horizontal header extremes, maxp counts,
 * loca offsets, the OS/2 average width and character range, table checksums and the
 * head checksum adjustment) are computed; the fixed fields follow fontTools'
 * FontBuilder defaults, which wrote the committed qualification font.
 */
final readonly class TrueTypeFont
{
    private const int MAC_EPOCH_OFFSET = 2082844800;
    /** Standard Macintosh glyph name indexes of post table format 2.0. */
    private const array STANDARD_NAMES = ['.notdef' => 0, '.null' => 1, 'nonmarkingreturn' => 2, 'space' => 3];
    /** OS/2 Unicode range bits by inclusive code point span. */
    private const array UNICODE_RANGES = [[0x0000, 0x007F, 0], [0xE000, 0xF8FF, 60]];
    /** Tables in the order fontTools writes a TrueType font's data. */
    private const array TABLE_ORDER = ['head', 'hhea', 'maxp', 'OS/2', 'hmtx', 'cmap', 'loca', 'glyf', 'name', 'post'];

    /**
     * @param array<string, list<list<array{int, int}>>> $outlines Glyph name => closed contours of on-curve points, in glyph order; `.notdef` comes first.
     * @param array<int, string> $characters Code point => glyph name.
     * @param array<string, int> $advances Glyph name => advance width.
     * @param array<int, string> $names Name ID => ASCII string, written for the Macintosh Roman and Windows Unicode platforms.
     */
    public function __construct(
        public array $outlines,
        public array $characters,
        public array $advances,
        public array $names,
        public int $unitsPerEm,
        public int $ascent,
        public int $descent,
        public int $createdUnixTime,
    ) {
        if (array_key_first($outlines) !== '.notdef') {
            throw new \InvalidArgumentException('The first glyph must be .notdef.');
        }
        foreach ($characters as $codePoint => $glyph) {
            if (!isset($outlines[$glyph]) || $codePoint < 0 || $codePoint > 0xFFFE) {
                throw new \InvalidArgumentException('Each mapped code point must lie in the Basic Multilingual Plane and name a glyph.');
            }
        }
        if (array_diff_key($outlines, $advances) !== []) {
            throw new \InvalidArgumentException('Every glyph needs an advance width.');
        }
    }

    public function compile(): string
    {
        $bounds = array_map(self::bounds(...), $this->outlines);
        $glyphs = array_map(self::glyph(...), $this->outlines, $bounds);
        $locations = [0];
        foreach ($glyphs as $glyph) {
            $locations[] = end($locations) + strlen($glyph);
        }
        if (end($locations) >= 0x20000) {
            throw new \InvalidArgumentException('The glyph data exceeds the short loca format.');
        }
        $tables = [
            'head' => $this->head($bounds),
            'hhea' => $this->horizontalHeader($bounds),
            'maxp' => $this->maximumProfile(),
            'OS/2' => $this->os2(),
            'hmtx' => $this->horizontalMetrics($bounds),
            'cmap' => $this->characterMap(),
            'loca' => pack('n*', ...array_map(static fn(int $offset): int => intdiv($offset, 2), $locations)),
            'glyf' => implode('', $glyphs),
            'name' => $this->nameTable(),
            'post' => $this->postScript(),
        ];
        $font = $this->assemble($tables);
        $adjustment = (0xB1B0AFBA - self::checksum($font)) & 0xFFFFFFFF;
        $headOffset = unpack('N', $font, 12 + 16 * array_search('head', self::sortedTags($tables), true) + 8)[1];
        return substr_replace($font, pack('N', $adjustment), $headOffset + 8, 4);
    }

    /** @param array<string, array{int, int, int, int}|null> $bounds */
    private function head(array $bounds): string
    {
        $box = self::union($bounds);
        $created = $this->createdUnixTime + self::MAC_EPOCH_OFFSET;
        return pack('NNNNnn', 0x00010000, 0x00010000, 0, 0x5F0F3CF5, 0x0003, $this->unitsPerEm)
            . pack('JJ', $created, $created)
            . self::int16(...$box)
            . pack('nnn', 0, 3, 2) . self::int16(0, 0);
    }

    /** @param array<string, array{int, int, int, int}|null> $bounds */
    private function horizontalHeader(array $bounds): string
    {
        $drawn = array_filter($bounds);
        $leftBearings = array_map(static fn(array $box): int => $box[0], $drawn);
        $rightBearings = array_map(fn(array $box, string $name): int => $this->advances[$name] - $box[0] - ($box[2] - $box[0]), $drawn, array_keys($drawn));
        $extents = array_map(static fn(array $box): int => $box[2], $drawn);
        return pack('N', 0x00010000)
            . self::int16($this->ascent, $this->descent, 0)
            . pack('n', max($this->advances))
            . self::int16($leftBearings === [] ? 0 : min($leftBearings), $rightBearings === [] ? 0 : min($rightBearings), $extents === [] ? 0 : max($extents), 1, 0, 0, 0, 0, 0, 0, 0)
            . pack('n', $this->longMetricCount());
    }

    private function maximumProfile(): string
    {
        $points = array_map(static fn(array $contours): int => array_sum(array_map(count(...), $contours)), $this->outlines);
        return pack('Nnnnnnnnnnnnnnn', 0x00010000, count($this->outlines), max($points), max(array_map(count(...), $this->outlines)), 0, 0, 2, 0, 0, 0, 0, 0, 0, 0, 0);
    }

    private function os2(): string
    {
        $widths = array_filter($this->advances, static fn(int $width): bool => $width > 0);
        $average = $widths === [] ? 0 : (int) floor(array_sum($widths) / count($widths) + 0.5);
        $ranges = [0, 0, 0, 0];
        foreach (array_keys($this->characters) as $codePoint) {
            $range = array_find(self::UNICODE_RANGES, static fn(array $range): bool => $codePoint >= $range[0] && $codePoint <= $range[1])
                ?? throw new \InvalidArgumentException(sprintf('No OS/2 Unicode range is known for U+%04X.', $codePoint));
            $ranges[intdiv($range[2], 32)] |= 1 << ($range[2] % 32);
        }
        $codePoints = array_keys($this->characters);
        return pack('nnnnn', 3, $average, 400, 5, 4) . str_repeat("\0", 22) . str_repeat("\0", 10)
            . pack('NNNN', ...$ranges) . '????'
            . pack('nnn', 0, min($codePoints), max($codePoints))
            . self::int16($this->ascent, $this->descent, 0)
            . pack('nnNNnnnnn', $this->ascent, -$this->descent, 0, 0, 0, 0, 0, 0x20, 0);
    }

    /** @param array<string, array{int, int, int, int}|null> $bounds */
    private function horizontalMetrics(array $bounds): string
    {
        $count = $this->longMetricCount();
        $metrics = '';
        foreach (array_keys($this->outlines) as $index => $name) {
            $leftBearing = $bounds[$name][0] ?? 0;
            $metrics .= $index < $count ? pack('n', $this->advances[$name]) . self::int16($leftBearing) : self::int16($leftBearing);
        }
        return $metrics;
    }

    private function longMetricCount(): int
    {
        $advances = array_map(fn(string $name): int => $this->advances[$name], array_keys($this->outlines));
        $count = count($advances);
        while ($count > 1 && $advances[$count - 2] === $advances[$count - 1]) {
            $count--;
        }
        return $count;
    }

    private function characterMap(): string
    {
        $glyphIds = array_flip(array_keys($this->outlines));
        $mapping = $this->characters;
        ksort($mapping);
        $segments = [];
        foreach ($mapping as $codePoint => $glyph) {
            $last = array_key_last($segments);
            if ($last !== null && $segments[$last][1] === $codePoint - 1 && $segments[$last][2] + $codePoint - $segments[$last][0] === $glyphIds[$glyph]) {
                $segments[$last][1] = $codePoint;
                continue;
            }
            $segments[] = [$codePoint, $codePoint, $glyphIds[$glyph]];
        }
        $segments[] = [0xFFFF, 0xFFFF, 0];
        $count = count($segments);
        $exponent = self::floorLog2($count);
        $subtable = pack('nnnnnnn', 4, 16 + 8 * $count, 0, 2 * $count, 2 ** $exponent * 2, $exponent, 2 * $count - 2 ** $exponent * 2)
            . pack('n*', ...array_column($segments, 1)) . pack('n', 0) . pack('n*', ...array_column($segments, 0))
            . pack('n*', ...array_map(static fn(array $segment): int => ($segment[2] - $segment[0]) & 0xFFFF, $segments))
            . str_repeat("\0", 2 * $count);
        return pack('nnnnNnnN', 0, 2, 0, 3, 20, 3, 1, 20) . $subtable;
    }

    private function nameTable(): string
    {
        $records = [];
        $names = $this->names;
        ksort($names);
        foreach ([[1, 0, 0], [3, 1, 0x409]] as [$platform, $encoding, $language]) {
            foreach ($names as $id => $value) {
                if (!mb_check_encoding($value, 'ASCII')) {
                    throw new \InvalidArgumentException('Name strings must be ASCII.');
                }
                $records[] = [$platform, $encoding, $language, $id, $platform === 1 ? $value : mb_convert_encoding($value, 'UTF-16BE', 'ASCII')];
            }
        }
        $storage = '';
        $offsets = [];
        $directory = '';
        foreach ($records as [$platform, $encoding, $language, $id, $bytes]) {
            if (!isset($offsets[$bytes])) {
                $offsets[$bytes] = strlen($storage);
                $storage .= $bytes;
            }
            $directory .= pack('nnnnnn', $platform, $encoding, $language, $id, strlen($bytes), $offsets[$bytes]);
        }
        return pack('nnn', 0, count($records), 6 + 12 * count($records)) . $directory . $storage;
    }

    private function postScript(): string
    {
        $indexes = [];
        $custom = '';
        $customCount = 0;
        foreach (array_keys($this->outlines) as $name) {
            if (isset(self::STANDARD_NAMES[$name])) {
                $indexes[] = self::STANDARD_NAMES[$name];
                continue;
            }
            if (strlen($name) > 63) {
                throw new \InvalidArgumentException('Glyph names are limited to 63 characters.');
            }
            $indexes[] = 258 + $customCount++;
            $custom .= chr(strlen($name)) . $name;
        }
        return pack('NNnnNNNNN', 0x00020000, 0, 0, 0, 0, 0, 0, 0, 0)
            . pack('n', count($indexes)) . pack('n*', ...$indexes) . $custom;
    }

    /** @param array<string, string> $tables */
    private function assemble(array $tables): string
    {
        $tags = self::sortedTags($tables);
        $exponent = self::floorLog2(count($tables));
        $directory = pack('Nnnnn', 0x00010000, count($tables), 2 ** $exponent * 16, $exponent, count($tables) * 16 - 2 ** $exponent * 16);
        $offset = 12 + 16 * count($tables);
        $offsets = [];
        $data = '';
        foreach (self::TABLE_ORDER as $tag) {
            $offsets[$tag] = $offset + strlen($data);
            $data .= self::padded($tables[$tag]);
        }
        foreach ($tags as $tag) {
            $directory .= $tag . pack('NNN', self::checksum(self::padded($tables[$tag])), $offsets[$tag], strlen($tables[$tag]));
        }
        return $directory . $data;
    }

    /**
     * @param array<string, string> $tables
     * @return list<string>
     */
    private static function sortedTags(array $tables): array
    {
        $tags = array_keys($tables);
        sort($tags, SORT_STRING);
        return $tags;
    }

    /**
     * @param list<list<array{int, int}>> $contours
     * @return array{int, int, int, int}|null
     */
    private static function bounds(array $contours): ?array
    {
        $points = array_merge(...$contours);
        if ($points === []) {
            return null;
        }
        $xs = array_column($points, 0);
        $ys = array_column($points, 1);
        return [min($xs), min($ys), max($xs), max($ys)];
    }

    /**
     * @param array<string, array{int, int, int, int}|null> $bounds
     * @return array{int, int, int, int}
     */
    private static function union(array $bounds): array
    {
        $drawn = array_values(array_filter($bounds));
        if ($drawn === []) {
            return [0, 0, 0, 0];
        }
        return [min(array_column($drawn, 0)), min(array_column($drawn, 1)), max(array_column($drawn, 2)), max(array_column($drawn, 3))];
    }

    /**
     * Simple-glyph data with the shortest encoding chosen point by point and runs of
     * equal flags folded into repeat counts.
     *
     * @param list<list<array{int, int}>> $contours
     * @param array{int, int, int, int}|null $box
     */
    private static function glyph(array $contours, ?array $box): string
    {
        if ($box === null) {
            return '';
        }
        $ends = [];
        $flags = [];
        $xs = '';
        $ys = '';
        $previous = [0, 0];
        $last = null;
        $repeat = 0;
        foreach ($contours as $contour) {
            foreach ($contour as $point) {
                $flag = 0x01;
                foreach ([0, 1] as $axis) {
                    $delta = $point[$axis] - $previous[$axis];
                    [$short, $same] = $axis === 0 ? [0x02, 0x10] : [0x04, 0x20];
                    $encoded = '';
                    if ($delta === 0) {
                        $flag |= $same;
                    } elseif ($delta >= -255 && $delta <= 255) {
                        $flag |= $short | ($delta > 0 ? $same : 0);
                        $encoded = chr(abs($delta));
                    } else {
                        $encoded = self::int16($delta);
                    }
                    if ($axis === 0) {
                        $xs .= $encoded;
                    } else {
                        $ys .= $encoded;
                    }
                }
                $previous = $point;
                if ($flag === $last && $repeat !== 255) {
                    $repeat++;
                    if ($repeat === 1) {
                        $flags[] = $flag;
                    } else {
                        $flags[count($flags) - 2] = $flag | 0x08;
                        $flags[count($flags) - 1] = $repeat;
                    }
                } else {
                    $repeat = 0;
                    $flags[] = $flag;
                }
                $last = $flag;
            }
            $ends[] = (end($ends) === false ? -1 : end($ends)) + count($contour);
        }
        $data = self::int16(count($contours), ...$box) . pack('n*', ...$ends) . pack('n', 0)
            . pack('C*', ...$flags) . $xs . $ys;
        return self::padded($data);
    }

    private static function floorLog2(int $value): int
    {
        return strlen(decbin($value)) - 1;
    }

    private static function int16(int ...$values): string
    {
        return pack('n*', ...array_map(static fn(int $value): int => $value & 0xFFFF, $values));
    }

    private static function padded(string $data): string
    {
        return $data . str_repeat("\0", (4 - strlen($data) % 4) % 4);
    }

    private static function checksum(string $data): int
    {
        $sum = 0;
        foreach (unpack('N*', self::padded($data)) ?: [] as $word) {
            $sum = ($sum + $word) & 0xFFFFFFFF;
        }
        return $sum;
    }
}
