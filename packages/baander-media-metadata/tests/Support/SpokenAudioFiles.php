<?php

declare(strict_types=1);

namespace Baander\MediaMetadata\Tests\Support;

/**
 * Makes small audiobook and podcast files with FFmpeg, one for each way a file keeps its chapters. FFmpeg cannot write
 * the tags of audiobook tools or a list of chapters in the `chpl` atom alone, so those are written here.
 */
final readonly class SpokenAudioFiles
{
    /** The chapters of every file that has some: title, start and end in seconds. */
    public const array CHAPTERS = [['Harbour', 0.0, 4.0], ['Ferry', 4.0, 9.0], ['Lamp Room', 9.0, 12.0]];

    /** Samples in one frame of an MP3 file at the sampling rate of these files. */
    public const int MP3_FRAME = 576;
    public const int RATE = 24000;

    /** The kinds of value that a `data` atom names. */
    private const int TEXT = 1;
    private const int INTEGER = 21;

    /** The formats in which a file of one hour is made, with FFmpeg's options for each. */
    private const array HOURS = [
        'vbr.mp3' => ['-c:a', 'libmp3lame', '-q:a', '4'],
        'vbr-no-length.mp3' => ['-c:a', 'libmp3lame', '-q:a', '4', '-write_xing', '0'],
        'cbr.mp3' => ['-c:a', 'libmp3lame', '-b:a', '64k'],
        'cbr-no-length.mp3' => ['-c:a', 'libmp3lame', '-b:a', '64k', '-write_xing', '0'],
        'aac.m4b' => ['-c:a', 'aac', '-b:a', '64k', '-movflags', '+faststart', '-f', 'mp4'],
        'opus.opus' => ['-c:a', 'libopus', '-b:a', '32k'],
        'vorbis.ogg' => ['-c:a', 'libvorbis', '-q:a', '1'],
        'flac.flac' => ['-c:a', 'flac'],
    ];

    /** Bånder's stream copy of an original file: `AudioRenditionExecutor` calls FFmpeg with the same options. */
    private const array COPIES = ['vbr-copy.mp4' => 'vbr.mp3', 'vbr-no-length-copy.mp4' => 'vbr-no-length.mp3'];

    public function __construct(private string $folder)
    {
    }

    public function write(): void
    {
        $tones = TimeMarks::source(12, self::RATE);
        $chapters = $this->folder . '/chapters.txt';
        file_put_contents($chapters, ";FFMETADATA1\n" . implode('', array_map(
            static fn (array $chapter): string => sprintf("[CHAPTER]\nTIMEBASE=1/1000\nSTART=%d\nEND=%d\ntitle=%s\n", $chapter[1] * 1000, $chapter[2] * 1000, $chapter[0]),
            self::CHAPTERS,
        )));
        $withChapters = ['-f', 'ffmetadata', '-i', $chapters, '-map', '0:a', '-map_chapters', '1', '-map_metadata:g', '-1'];
        $aac = ['-c:a', 'aac', '-b:a', '16k', '-f', 'mp4'];
        $mp3 = ['-c:a', 'libmp3lame', '-b:a', '16k', '-id3v2_version', '0'];

        $track = $this->folder . '/chapter-track.m4b';
        $this->encode($tones, [...$withChapters, ...$aac], $track);
        self::tagMp4($track, self::bookAtoms());

        $list = $this->folder . '/chapter-list.m4b';
        $this->encode($tones, $aac, $list);
        self::tagMp4($list, self::bookAtoms(), self::CHAPTERS);

        $id3 = $this->folder . '/id3-chapters.mp3';
        $this->encode($tones, $mp3, $id3);
        file_put_contents($id3, self::id3Tag() . file_get_contents($id3));

        $this->encode($tones, $mp3, $this->folder . '/cue-sheet.mp3');
        file_put_contents($this->folder . '/cue-sheet.cue', self::cueSheet('cue-sheet.mp3'));

        $opus = $this->folder . '/comment-chapters.opus';
        $this->encode($tones, [
            ...$withChapters, '-c:a', 'libopus', '-b:a', '12k', '-metadata', 'TITLE=The Paper Lighthouse', '-metadata', 'ARTIST=Lone Hertz',
            '-metadata', 'COMPOSER=Ib Mossin', '-metadata', 'NARRATOR=Ib Mossin', '-metadata', 'SERIES=Harbour Nights', '-metadata', 'SERIES-PART=2',
        ], $opus);
        self::spreadComments($opus);

        // Without the bit reservoir each frame stands alone, so the stream can be repeated.
        $this->encode($tones, ['-c:a', 'libmp3lame', '-q:a', '6', '-reservoir', '0', '-write_xing', '0', '-id3v2_version', '0'], $this->folder . '/no-length.mp3');
        unlink($chapters);
    }

    /** Files of one hour with time marks, of 19 to 236 MB each. Those that exist stay. */
    public function writeHours(): void
    {
        $marks = $this->folder . '/marks.wav';
        foreach (self::HOURS as $name => $options) {
            if (is_file($this->folder . '/' . $name)) {
                continue;
            }
            if (!is_file($marks)) {
                $this->encode(TimeMarks::source(3600, 44100), ['-c:a', 'pcm_s16le'], $marks);
            }
            $this->run(['-i', $marks, '-map_metadata', '-1', ...$options], $this->folder . '/' . $name);
        }
        foreach (self::COPIES as $name => $original) {
            if (!is_file($this->folder . '/' . $name)) {
                $this->run(['-i', $this->folder . '/' . $original, '-map', '0:0', '-c:a', 'copy', '-vn', '-sn', '-dn', '-movflags', '+faststart', '-f', 'mp4'], $this->folder . '/' . $name);
            }
        }
    }

    /** @return list<string> */
    public static function hours(): array
    {
        return [...array_keys(self::HOURS), ...array_keys(self::COPIES)];
    }

    /**
     * The seconds of an MP3 stream without tags: its frames, counted. The files here have frames of MPEG 2, layer III.
     */
    public static function mp3Length(string $stream): float
    {
        $rates = [0, 8, 16, 24, 32, 40, 48, 56, 64, 80, 96, 112, 128, 144, 160];
        for ($offset = $frames = 0; $offset < strlen($stream); ++$frames) {
            $header = unpack('N', $stream, $offset)[1];
            if ($header >> 16 !== 0xFFF3) {
                throw new \UnexpectedValueException('No MPEG 2 layer III frame at byte ' . $offset . '.');
            }
            $offset += intdiv(72000 * $rates[$header >> 12 & 15], self::RATE) + ($header >> 9 & 1);
        }

        return $frames * self::MP3_FRAME / self::RATE;
    }

    /**
     * Replaces the `udta` atom of a file whose `moov` atom stands last, so that no sample moves.
     *
     * @param list<array{string, float, float}> $chapters what the `chpl` atom lists; none leaves the atom out
     */
    public static function tagMp4(string $path, string $tags, array $chapters = []): void
    {
        $file = file_get_contents($path) ?: throw new \RuntimeException('Cannot read ' . $path);
        $atoms = self::atoms($file);
        $moov = array_last($atoms);
        if ($moov['type'] !== 'moov') {
            throw new \UnexpectedValueException('The moov atom does not stand last.');
        }
        $kept = array_filter(self::atoms($moov['data']), static fn (array $atom): bool => $atom['type'] !== 'udta');
        $handler = self::atom('hdlr', pack('NN', 0, 0) . 'mdirappl' . str_repeat("\0", 9));
        $list = $chapters === [] ? '' : self::chapterList($chapters);
        $data = self::atom('udta', self::atom('meta', pack('N', 0) . $handler . self::atom('ilst', $tags)) . $list);
        $content = implode('', array_map(static fn (array $atom): string => self::atom($atom['type'], $atom['data']), $kept)) . $data;
        file_put_contents($path, substr($file, 0, -strlen($moov['data']) - 8) . self::atom('moov', $content));
    }

    /**
     * The layout of mp4v2, which m4b tools use: a count of 32 bits after a reserved byte. Times are in units of 100 ns.
     *
     * @param list<array{string, float, float}> $chapters
     */
    private static function chapterList(array $chapters): string
    {
        $entries = array_map(static fn (array $chapter): string => pack('J', (int) ($chapter[1] * 10_000_000)) . chr(strlen($chapter[0])) . $chapter[0], $chapters);

        return self::atom('chpl', "\x01\0\0\0\0" . pack('N', count($chapters)) . implode('', $entries));
    }

    private static function bookAtoms(): string
    {
        return self::tagAtom("\xA9nam", 'The Paper Lighthouse') . self::tagAtom("\xA9alb", 'The Paper Lighthouse')
            . self::tagAtom("\xA9ART", 'Lone Hertz') . self::tagAtom("\xA9wrt", 'Ib Mossin') . self::tagAtom("\xA9nrt", 'Ib Mossin')
            . self::tagAtom("\xA9pub", 'Bånder Press') . self::tagAtom("\xA9day", '2024-03-05') . self::tagAtom('desc', 'A keeper folds a light.')
            . self::tagAtom('ldes', 'A keeper folds a light out of old letters.') . self::tagAtom("\xA9mvn", 'Harbour Nights')
            . self::tagAtom("\xA9mvi", pack('n', 2), self::INTEGER)
            . self::freeform('SUBTITLE', 'A Harbour Story') . self::freeform('SERIES', 'Harbour Nights') . self::freeform('SERIES-PART', '2')
            . self::freeform('ASIN', 'B000000000');
    }

    private static function tagAtom(string $type, string $value, int $kind = self::TEXT): string
    {
        return self::atom($type, self::atom('data', pack('NN', $kind, 0) . $value));
    }

    private static function freeform(string $name, string $text): string
    {
        return self::atom('----', self::atom('mean', pack('N', 0) . 'com.apple.iTunes') . self::atom('name', pack('N', 0) . $name) . self::atom('data', pack('NN', self::TEXT, 0) . $text));
    }

    private static function atom(string $type, string $data): string
    {
        return pack('N', strlen($data) + 8) . $type . $data;
    }

    /** @return non-empty-list<array{type: string, data: string}> */
    private static function atoms(string $data): array
    {
        $atoms = [];
        for ($offset = 0; $offset < strlen($data); $offset += $size) {
            $size = unpack('N', $data, $offset)[1];
            $atoms[] = ['type' => substr($data, $offset + 4, 4), 'data' => substr($data, $offset + 8, $size - 8)];
        }

        return $atoms ?: throw new \UnexpectedValueException('No atoms.');
    }

    /**
     * Puts the first 255 bytes of the comment header on a page of their own. A header with a cover always covers several
     * pages, and the chapters stand after the cover.
     */
    private static function spreadComments(string $path): void
    {
        $file = file_get_contents($path) ?: throw new \RuntimeException('Cannot read ' . $path);
        $pages = [];
        for ($offset = 0; $offset < strlen($file); $offset += $size) {
            $segments = substr($file, $offset + 27, ord($file[$offset + 26]));
            $size = 27 + strlen($segments) + array_sum(unpack('C*', $segments) ?: []);
            $pages[] = ['flags' => ord($file[$offset + 5]), 'position' => substr($file, $offset + 6, 8), 'segments' => $segments, 'data' => substr($file, $offset + 27 + strlen($segments), $size - 27 - strlen($segments))];
        }
        [$head, $comments] = $pages;
        // A page on which no packet ends has the position -1, and the page after it says that it goes on with a packet.
        $first = ['flags' => 0, 'position' => str_repeat("\xFF", 8), 'segments' => "\xFF", 'data' => substr($comments['data'], 0, 255)];
        $rest = ['flags' => 1, 'segments' => substr($comments['segments'], 1), 'data' => substr($comments['data'], 255)] + $comments;
        $serial = substr($file, 14, 4);
        $spread = '';
        foreach ([$head, $first, $rest, ...array_slice($pages, 2)] as $number => $page) {
            $start = "OggS\0" . chr($page['flags']) . $page['position'] . $serial . pack('V', $number);
            $end = chr(strlen($page['segments'])) . $page['segments'] . $page['data'];
            $spread .= $start . pack('V', self::oggChecksum($start . "\0\0\0\0" . $end)) . $end;
        }
        file_put_contents($path, $spread);
    }

    /** CRC-32 of the polynomial 0x04C11DB7 without the reversal of bits that PHP's `crc32()` has. */
    private static function oggChecksum(string $page): int
    {
        $sum = 0;
        foreach (unpack('C*', $page) ?: [] as $byte) {
            $sum ^= $byte << 24;
            for ($bit = 0; $bit < 8; ++$bit) {
                $sum = ($sum << 1 ^ ($sum & 0x80000000 ? 0x04C11DB7 : 0)) & 0xFFFFFFFF;
            }
        }

        return $sum;
    }

    /** An ID3v2.4 tag with the frames of audiobook and podcast tools. Its last chapter is stored first. */
    private static function id3Tag(): string
    {
        $chapters = array_map(
            static fn (int $index, array $chapter): string => self::frame('CHAP', "chp$index\0" . pack('NNNN', $chapter[1] * 1000, $chapter[2] * 1000, 0xFFFFFFFF, 0xFFFFFFFF) . self::textFrame('TIT2', $chapter[0])),
            array_keys(self::CHAPTERS),
            self::CHAPTERS,
        );
        $frames = self::textFrame('TIT2', 'The Paper Lighthouse') . self::textFrame('TIT3', 'A Harbour Story') . self::textFrame('TALB', 'The Paper Lighthouse')
            . self::textFrame('TPE1', "Lone Hertz\0Poul Bundgaard") . self::textFrame('TPE2', 'Lone Hertz') . self::textFrame('TCOM', 'Ib Mossin')
            . self::textFrame('TPUB', 'Bånder Press') . self::textFrame('TDRC', '2024') . self::textFrame('TDRL', '2024-03-05')
            . self::textFrame('MVNM', 'Harbour Nights') . self::textFrame('MVIN', '2') . self::textFrame('TXXX', "SERIES\0Harbour Nights") . self::textFrame('TXXX', "SERIES-PART\0" . '2')
            . self::textFrame('TDES', 'A keeper folds a light.') . self::textFrame('TGID', 'lighthouse-2') . self::frame('WFED', 'https://baander.app/lighthouse.xml')
            . self::frame('CTOC', "toc\0\x03\x03chp0\0chp1\0chp2\0") . implode('', array_reverse($chapters));

        return "ID3\x04\0\0" . self::syncSafe(strlen($frames)) . $frames;
    }

    private static function textFrame(string $id, string $text): string
    {
        return self::frame($id, "\x03" . $text);
    }

    private static function frame(string $id, string $data): string
    {
        return $id . self::syncSafe(strlen($data)) . "\0\0" . $data;
    }

    private static function syncSafe(int $size): string
    {
        return pack('C4', $size >> 21 & 127, $size >> 14 & 127, $size >> 7 & 127, $size & 127);
    }

    private static function cueSheet(string $file): string
    {
        $sheet = "PERFORMER \"Lone Hertz\"\nTITLE \"The Paper Lighthouse\"\nFILE \"$file\" MP3\n";
        foreach (self::CHAPTERS as $index => [$title, $start]) {
            $sheet .= sprintf("  TRACK %02d AUDIO\n    TITLE \"%s\"\n    INDEX 01 %02d:%02d:00\n", $index + 1, $title, intdiv((int) $start, 60), (int) $start % 60);
        }

        return $sheet;
    }

    /** @param list<string> $options */
    private function encode(string $source, array $options, string $path): void
    {
        $this->run(['-f', 'lavfi', '-i', $source, ...$options], $path);
    }

    /** @param list<string> $arguments */
    private function run(array $arguments, string $path): void
    {
        $command = array_map(escapeshellarg(...), ['ffmpeg', '-nostdin', '-v', 'error', '-y', ...$arguments, '-fflags', '+bitexact', '-flags:a', '+bitexact', $path]);
        exec(implode(' ', $command) . ' 2>&1', $output, $code);
        if ($code !== 0) {
            throw new \RuntimeException('FFmpeg failed: ' . implode("\n", $output));
        }
    }
}
