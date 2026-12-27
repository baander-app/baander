<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg;

use App\Transcode\Infrastructure\FFmpeg\MatroskaSubtitleExcerpt;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MatroskaSubtitleExcerptTest extends TestCase
{
    private const string MKVMERGE = "mkvmerge v92.0 ('Everglow') 64-bit";

    private const int EVERYTHING = 1 << 20;

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-excerpt-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->directory . '/*') ?: []);
        rmdir($this->directory);
    }

    public function testOnlyTheBlocksOfTheWantedStreamsAreCopied(): void
    {
        [$streams, $excerpt] = $this->excerpt(self::film(), [1, 2]);

        self::assertSame([1, 2], $streams);
        self::assertStringContainsString('first line', $excerpt);
        self::assertStringContainsString('second line', $excerpt);
        self::assertStringContainsString('zweite Zeile', $excerpt);
        self::assertStringNotContainsString('picture', $excerpt);
        self::assertStringNotContainsString('zweite', $this->excerpt(self::film(), [1])[1]);
    }

    /** Older versions of FFmpeg list only the first of these blocks, and write them side by side. */
    public function testBlocksBesideAListedOneWithItsTrackAndTimeAreCopied(): void
    {
        $blocks = [[2, 5, 'a sign'], [2, 5, 'its shadow'], [1, 5, 'picture'], [2, 9, 'unlisted, of a later time']];
        [$streams, $excerpt] = $this->excerpt(self::film([$blocks], muxer: 'Lavf57.0', listed: [0 => [0 => 2]]), [1]);

        self::assertSame([1], $streams);
        self::assertStringContainsString('a sign', $excerpt);
        self::assertStringContainsString('its shadow', $excerpt);
        self::assertStringNotContainsString('picture', $excerpt);
        self::assertStringNotContainsString('unlisted', $excerpt);
    }

    public function testABlockOfATimeThatHasSeveralIsCopiedOnce(): void
    {
        $blocks = [[2, 5, 'a sign'], [2, 5, 'its shadow'], [2, 9, 'later']];
        $excerpt = (string) $this->excerpt(self::film([$blocks]), [1])[1];

        self::assertSame([1, 1, 1], array_map(static fn (array $block): int => substr_count($excerpt, $block[2]), $blocks));
    }

    /** @return iterable<string, array{string}> */
    public static function filmsToReadWhole(): iterable
    {
        yield 'an empty file' => [''];
        yield 'another container' => ["\0\0\0\x18ftypisom" . str_repeat("\0", 64)];
        yield 'an index without subtitle blocks' => [self::film(listed: [])];
        yield 'no index' => [self::film(index: false)];
        yield 'fewer listed blocks than the statistics count' => [self::film(muxer: 'libmatroska', writer: self::MKVMERGE, listed: [0 => [1 => 2]], frames: [2 => 2])];
        yield 'an unknown muxer without statistics' => [self::film(muxer: 'libmakemkv v1.17', writer: 'MakeMKV v1.17')];
        yield 'an index without positions in the cluster' => [self::film(relative: false)];
        yield 'an index that names a block of another track' => [self::film(listed: [0 => [0 => 2]])];
        yield 'an index that places a cluster past every file' => [self::film(clusterAt: PHP_INT_MAX)];
        yield 'an index that places a block past every file' => [self::film(blockAt: PHP_INT_MAX)];
        yield 'an index that places a cluster where none is' => [substr_replace(self::film(), "\x76", (int) strrpos(self::film(), "\x1F\x43\xB6\x75") + 3, 1)];
        yield 'an index that lists a block twice' => [self::film(repeated: 2)];
        yield 'a cut file' => [substr(self::film(), 0, -20)];
        yield 'data behind the segment' => [self::film() . 'more'];
        yield 'an FFmpeg film with blocks before time zero, which its index leaves out' => [self::film([[[1, 0xFF00, 'picture'], [2, 0xFF80, 'early'], [2, 1, 'text']]], listed: [0 => [2 => 2]])];
        yield 'a header that is longer than any' => [self::film(document: str_repeat('matroska', 1000))];
        yield 'a cluster time that is no number' => [self::film(beforeBlocks: "\xE7\x89" . str_repeat("\0", 9))];
        yield 'a cluster time behind many elements' => [self::film(beforeBlocks: str_repeat("\xEC\x80", 300) . self::number("\xE7", 0))];
        $elements = array_map(static fn (int $kind): string => pack('n', 0x4000 + $kind) . "\x80", range(1, 300));
        yield 'an index entry of many kinds of elements' => [self::film(withCue: implode('', $elements))];
        yield 'a seek head of many entries' => [self::film(seeks: 300)];
        $film = self::film([[[2, 1, '']]]);
        yield 'a block without room for its time' => [str_replace("\xA3\x84\x82\0\1\x80", "\xA3\x82\x82\0\xEC\x80", $film)];
        $film = self::film([[[2, 1, 'text']]]);
        yield 'a block that reaches past its cluster' => [str_replace("\xA3\x88", "\xA3\x90", $film)];
    }

    #[DataProvider('filmsToReadWhole')]
    public function testAFilmWhoseIndexCannotBeTrustedLeavesNoFile(string $film): void
    {
        [$streams, $excerpt] = $this->excerpt($film, [1]);

        self::assertSame([], $streams);
        self::assertNull($excerpt);
    }

    public function testStatisticsVouchForAnUnknownMuxer(): void
    {
        self::assertSame([1], $this->excerpt(self::film(muxer: 'another', writer: 'another', frames: [2 => 2, 3 => 5]), [1, 2])[0]);
    }

    public function testMkvmergeListsEveryBlockAlsoWithoutStatistics(): void
    {
        self::assertSame([1], $this->excerpt(self::film(muxer: 'libmatroska', writer: self::MKVMERGE), [1])[0]);
    }

    public function testACopyMadeWithFfmpegMayHoldTheStatisticsOfItsSource(): void
    {
        self::assertSame([1], $this->excerpt(self::film(frames: [2 => 900]), [1])[0]);
    }

    /** FFmpeg makes no stream of a button track, nor of a track whose codec does not fit its type. */
    public function testStreamsAreNumberedAsFfmpegNumbersThem(): void
    {
        $tracks = [[1, 1, 'V_VP8'], [7, 0x12, 'B_VOBBTN'], [8, 2, 'S_TEXT/UTF8'], [2, 0x11, 'S_TEXT/UTF8']];

        self::assertSame([1], $this->excerpt(self::film(tracks: $tracks), [1])[0]);
        self::assertSame([], $this->excerpt(self::film(tracks: $tracks), [3])[0]);
    }

    public function testTheReadingEndsWhenItIsAskedTo(): void
    {
        file_put_contents($this->directory . '/film', self::film());

        self::assertSame([], MatroskaSubtitleExcerpt::write($this->directory . '/film', [1], $this->directory . '/excerpt', self::EVERYTHING, static fn (): bool => false));
        self::assertFileDoesNotExist($this->directory . '/excerpt');
    }

    public function testAFilmSwappedForALinkIsNotRead(): void
    {
        file_put_contents($this->directory . '/other', self::film());
        symlink('other', $this->directory . '/film');

        self::assertSame([], MatroskaSubtitleExcerpt::write($this->directory . '/film', [1], $this->directory . '/excerpt', self::EVERYTHING, static fn (): bool => true));
        self::assertFileDoesNotExist($this->directory . '/excerpt');
    }

    public function testBlocksPastTheLimitAreNotCopied(): void
    {
        file_put_contents($this->directory . '/film', self::film());
        $write = fn (int $limit): array => MatroskaSubtitleExcerpt::write($this->directory . '/film', [1], $this->directory . '/excerpt', $limit, static fn (): bool => true);

        self::assertSame([], $write(20));
        self::assertFileDoesNotExist($this->directory . '/excerpt');
        self::assertSame([1], $write(60));
    }

    /**
     * @param list<int> $streams
     * @return array{list<int>, ?string}
     */
    private function excerpt(string $film, array $streams): array
    {
        $path = $this->directory . '/film-' . bin2hex(random_bytes(4));
        file_put_contents($path, $film);
        $written = MatroskaSubtitleExcerpt::write($path, $streams, $path . '.excerpt', self::EVERYTHING, static fn (): bool => true);

        return [$written, is_file($path . '.excerpt') ? (string) file_get_contents($path . '.excerpt') : null];
    }

    /**
     * A film of one video track and two subtitle tracks, numbered 1 to 3. Its index and its statistics lie
     * behind the clusters, where the seek head names them.
     *
     * @param list<list<array{int, int, string}>> $clusters the track, time and content of each block
     * @param null|array<int, array<int, int>> $listed the track the index names, by cluster and block; null for every subtitle block
     * @param list<array{int, int, string}> $tracks number, type and codec
     * @param array<int, int> $frames the number of blocks the statistics state, by track
     */
    private static function film(
        array $clusters = [[[1, 0, 'picture'], [2, 1, 'first line'], [3, 1, 'erste Zeile']], [[1, 40, 'picture'], [2, 41, 'second line'], [3, 41, 'zweite Zeile']]],
        string $muxer = 'Lavf62.12.104',
        string $writer = 'Lavf62.12.104',
        ?array $listed = null,
        array $tracks = [[1, 1, 'V_VP8'], [2, 0x11, 'S_TEXT/UTF8'], [3, 0x11, 'S_TEXT/ASS']],
        array $frames = [],
        bool $index = true,
        bool $relative = true,
        int $repeated = 1,
        ?int $clusterAt = null,
        ?int $blockAt = null,
        string $document = 'matroska',
        ?string $beforeBlocks = null,
        string $withCue = '',
        int $seeks = 1,
    ): string {
        $seekHead = static function (int $cues, int $tags) use ($seeks): string {
            $toCues = self::element("\x53\xAB", "\x1C\x53\xBB\x6B") . self::number("\x53\xAC", $cues);
            $toTags = self::element("\x53\xAB", "\x12\x54\xC3\x67") . self::number("\x53\xAC", $tags);

            return self::element("\x11\x4D\x9B\x74", str_repeat(self::element("\x4D\xBB", $toCues) . self::element("\x4D\xBB", $toTags), $seeks));
        };
        $entries = '';
        foreach ($tracks as [$number, $type, $codec]) {
            $entries .= self::element("\xAE", self::number("\xD7", $number) . self::number("\x73\xC5", $number) . self::number("\x83", $type) . self::element("\x86", $codec));
        }
        $apps = self::element("\x4D\x80", $muxer) . self::element("\x57\x41", $writer);
        $header = self::element("\x15\x49\xA9\x66", $apps) . self::element("\x16\x54\xAE\x6B", $entries);
        $behindSeekHead = strlen($seekHead(0, 0));
        $body = $header;
        $points = '';
        foreach ($clusters as $order => $blocks) {
            $position = $behindSeekHead + strlen($body);
            $content = $beforeBlocks ?? self::number("\xE7", $order);
            foreach ($blocks as $place => [$track, $time, $text]) {
                $named = $listed === null ? ($track === 1 ? null : $track) : ($listed[$order][$place] ?? null);
                if ($named !== null) {
                    $where = self::number("\xF7", $named) . self::number("\xF1", $clusterAt ?? $position) . ($relative ? self::number("\xF0", $blockAt ?? strlen($content)) : '') . $withCue;
                    $point = self::number("\xB3", $time) . self::element("\xB7", $where);
                    $points .= str_repeat(self::element("\xBB", $point), $repeated);
                }
                $content .= self::element("\xA3", chr(0x80 | $track) . pack('n', $time) . "\x80" . $text);
            }
            $body .= self::element("\x1F\x43\xB6\x75", $content);
        }
        $padding = self::element("\xEC", 'padding');
        $cues = $index ? self::element("\x1C\x53\xBB\x6B", $points . $padding) : '';
        $statistics = $padding;
        foreach ($frames as $track => $count) {
            $target = self::element("\x63\xC0", self::number("\x63\xC5", $track));
            $value = self::element("\x45\xA3", 'NUMBER_OF_FRAMES') . self::element("\x44\x87", (string) $count);
            $statistics .= self::element("\x73\x73", $target . self::element("\x67\xC8", $value));
        }
        $toCues = $behindSeekHead + strlen($body);
        $segment = $seekHead($toCues, $toCues + strlen($cues)) . $body . $cues . self::element("\x12\x54\xC3\x67", $statistics);

        return self::element("\x1A\x45\xDF\xA3", self::element("\x42\x82", $document)) . self::element("\x18\x53\x80\x67", $segment);
    }

    private static function number(string $id, int $number): string
    {
        return self::element($id, pack('J', $number));
    }

    private static function element(string $id, string $content): string
    {
        return $id . (strlen($content) < 127 ? chr(0x80 | strlen($content)) : pack('J', 1 << 56 | strlen($content))) . $content;
    }
}
