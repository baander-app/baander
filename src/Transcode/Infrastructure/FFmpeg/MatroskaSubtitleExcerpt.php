<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg;

use App\Shared\Application\Service\OpenedFile;

/**
 * Copies the subtitle blocks of a Matroska film into a small Matroska file, which FFmpeg reads in the
 * film's place.
 *
 * The blocks of a subtitle lie all along a film, so FFmpeg reads a film whole to write one subtitle.
 * mkvmerge, FFmpeg and HandBrake list each of these blocks in the film's cue index with its position.
 * The small file repeats the EBML header, the segment information and the track list byte for byte, so
 * FFmpeg numbers and decodes its streams as it does the film's, and the blocks keep the times of their
 * clusters. Its own start time is that of the first subtitle: pass FFmpeg the film's.
 */
final class MatroskaSubtitleExcerpt
{
    /** The index of a film with 48 image subtitles holds 5 MB. */
    private const int MAX_INDEX_BYTES = 16 * 1024 * 1024;

    private const int MAX_SECTION_BYTES = 4 * 1024 * 1024;

    /** What the wanted blocks of one cluster may hold; they are kept in memory until all are read. */
    private const int MAX_CLUSTER_BYTES = 8 * 1024 * 1024;

    /** How many elements are passed over in search of one, and how many kinds of them one may hold. */
    private const int MAX_ELEMENTS = 256;

    private const int MAX_BLOCKS = 100_000;

    /** Holds the header of a cluster with its time, and most text blocks whole. */
    private const int WINDOW_BYTES = 2048;

    /** How many clusters are read between two questions whether to go on. */
    private const int CLUSTERS_BETWEEN_QUESTIONS = 32;

    private const int EBML = 0x1A45DFA3;
    private const int SEGMENT = 0x18538067;
    private const int SEEK_HEAD = 0x114D9B74;
    private const int SEEK = 0x4DBB;
    private const int SEEK_ID = 0x53AB;
    private const int SEEK_POSITION = 0x53AC;
    private const int INFO = 0x1549A966;
    private const int MUXING_APP = 0x4D80;
    private const int WRITING_APP = 0x5741;
    private const int TRACKS = 0x1654AE6B;
    private const int TRACK_ENTRY = 0xAE;
    private const int TRACK_NUMBER = 0xD7;
    private const int TRACK_UID = 0x73C5;
    private const int TRACK_TYPE = 0x83;
    private const int CODEC_ID = 0x86;
    private const int CUES = 0x1C53BB6B;
    private const int CUE_POINT = 0xBB;
    private const int CUE_TRACK_POSITIONS = 0xB7;
    private const int CUE_TRACK = 0xF7;
    private const int CUE_CLUSTER_POSITION = 0xF1;
    private const int CUE_RELATIVE_POSITION = 0xF0;
    private const int TAGS = 0x1254C367;
    private const int TAG = 0x7373;
    private const int TARGETS = 0x63C0;
    private const int TAG_TRACK_UID = 0x63C5;
    private const int SIMPLE_TAG = 0x67C8;
    private const int TAG_NAME = 0x45A3;
    private const int TAG_STRING = 0x4487;
    private const int CLUSTER = 0x1F43B675;
    private const int TIMESTAMP = 0xE7;
    private const int SIMPLE_BLOCK = 0xA3;
    private const int BLOCK_GROUP = 0xA0;
    private const int BLOCK = 0xA1;

    private const int SUBTITLE_TRACK = 0x11;

    /** How the codec IDs begin that FFmpeg accepts for a type of track; it numbers no stream for any other track. */
    private const array STREAM_CODECS = [0x01 => 'V', 0x02 => 'A', self::SUBTITLE_TRACK => 'SD', 0x21 => 'SD'];

    private string $window = '';

    private int $windowStart = 0;

    /** The blocks copied so far, those the index does not list included. */
    private int $blocks = 0;

    /**
     * @param resource $film
     * @param \Closure(): bool $continue
     */
    private function __construct(private $film, private readonly int $size, private readonly \Closure $continue)
    {
    }

    /**
     * Writes the blocks of the given streams, as FFmpeg numbers them, to a new file. Streams are left out
     * whose blocks the index does not, or may not, list completely.
     *
     * @param list<int> $streams
     * @param int $limit the most bytes the blocks may hold
     * @param \Closure(): bool $continue asked while the film is read; false ends the reading
     *
     * @return list<int> the streams the file holds; empty when there is no file and the film has to be read whole
     */
    public static function write(string $film, array $streams, string $path, int $limit, \Closure $continue): array
    {
        $opened = OpenedFile::at($film);
        if ($opened === null) {
            return [];
        }
        $source = $opened->stream;
        // A buffered stream would read 8 KiB at every position.
        stream_set_read_buffer($source, 0);
        try {
            return new self($source, $opened->size, $continue)->copy($streams, $path, $limit);
        } catch (\UnexpectedValueException) {
            @unlink($path);

            return [];
        } finally {
            fclose($source);
        }
    }

    /**
     * @param list<int> $streams
     * @return list<int>
     */
    private function copy(array $streams, string $path, int $limit): array
    {
        [$ebml, , $headerEnd] = $this->header(0);
        [$segment, $start, $end] = $this->header($headerEnd);
        if ($ebml !== self::EBML || $headerEnd > self::WINDOW_BYTES || $segment !== self::SEGMENT || $end !== $this->size) {
            throw self::unusable();
        }
        $sections = $this->sections($start, $end);
        $info = $this->section($sections, self::INFO);
        $tracks = $this->section($sections, self::TRACKS);
        $wanted = self::subtitleTracks($tracks, $streams);
        if ($wanted === []) {
            return [];
        }
        [$clusters, $counts] = $this->listedBlocks($this->section($sections, self::CUES), $wanted, $start);
        $frames = isset($sections[self::TAGS]) ? self::frameCounts($this->section($sections, self::TAGS)) : [];
        $apps = self::fields($info);
        $byFfmpeg = str_starts_with($apps[self::MUXING_APP] ?? '', 'Lavf') && !$this->startsBeforeZero($sections);
        $byMkvmerge = str_starts_with($apps[self::WRITING_APP] ?? '', 'mkvmerge ');
        $complete = array_filter(
            $wanted,
            static fn (array $track, int $number): bool => self::listsEveryBlock($counts[$number] ?? 0, $frames[$track['uid']] ?? null, $byFfmpeg, $byMkvmerge),
            ARRAY_FILTER_USE_BOTH,
        );
        if ($complete === []) {
            return [];
        }
        $header = $this->read(0, $headerEnd)
            . self::id(self::SEGMENT) . "\x01" . str_repeat("\xFF", 7)
            . self::element(self::INFO, $info)
            . self::element(self::TRACKS, $tracks);
        $this->writeBlocks($clusters, $complete, $path, $header, $limit);

        return array_column($complete, 'stream');
    }

    /**
     * Where the segment's header sections lie, those before the first cluster and those the seek head names,
     * and that cluster.
     *
     * @return array<int, array{int, int}> start and end of the content by element ID
     */
    private function sections(int $start, int $end): array
    {
        $sections = [];
        for ($position = $start, $seen = 0; $position < $end && $seen < self::MAX_ELEMENTS && !isset($sections[self::CLUSTER]); $seen++) {
            [$id, $from, $position] = $this->header($position);
            $sections[$id] ??= [$from, $position];
        }
        if (!isset($sections[self::SEEK_HEAD])) {
            return $sections;
        }
        $seekHead = $this->section($sections, self::SEEK_HEAD);
        $seen = 0;
        foreach (self::children($seekHead) as [$id, $from, $to]) {
            if (++$seen > self::MAX_ELEMENTS) {
                throw self::unusable();
            }
            $seek = $id === self::SEEK ? self::fields($seekHead, $from, $to) : [];
            $named = self::unsigned($seek[self::SEEK_ID] ?? '');
            if (!isset($seek[self::SEEK_POSITION]) || isset($sections[$named]) || !in_array($named, [self::INFO, self::TRACKS, self::CUES, self::TAGS], true)) {
                continue;
            }
            [$found, $first, $last] = $this->header($start + $this->offset($seek[self::SEEK_POSITION]));
            if ($found === $named) {
                $sections[$named] = [$first, $last];
            }
        }

        return $sections;
    }

    /** @param array<int, array{int, int}> $sections */
    private function section(array $sections, int $id): string
    {
        [$from, $to] = $sections[$id] ?? throw self::unusable();
        if ($to - $from > ($id === self::CUES ? self::MAX_INDEX_BYTES : self::MAX_SECTION_BYTES)) {
            throw self::unusable();
        }

        return $this->read($from, $to - $from);
    }

    /**
     * The subtitle tracks among the given streams, by the number their blocks carry.
     *
     * @param list<int> $streams
     * @return array<int, array{stream: int, uid: int}>
     */
    private static function subtitleTracks(string $tracks, array $streams): array
    {
        $wanted = [];
        $stream = 0;
        foreach (self::children($tracks) as [$id, $from, $to]) {
            if ($id !== self::TRACK_ENTRY) {
                continue;
            }
            $track = self::fields($tracks, $from, $to);
            $type = self::unsigned($track[self::TRACK_TYPE] ?? '');
            $codec = $track[self::CODEC_ID] ?? '';
            if ($codec === '' || !str_contains(self::STREAM_CODECS[$type] ?? '', $codec[0])) {
                continue;
            }
            if ($type === self::SUBTITLE_TRACK && in_array($stream, $streams, true)) {
                $wanted[self::unsigned($track[self::TRACK_NUMBER] ?? '')] = ['stream' => $stream, 'uid' => self::unsigned($track[self::TRACK_UID] ?? '')];
            }
            $stream++;
        }

        return $wanted;
    }

    /**
     * The blocks the index lists for the wanted tracks.
     *
     * @param array<int, array{stream: int, uid: int}> $wanted
     * @return array{array<int, array<int, int>>, array<int, int>} each block's track by the position of its
     *         cluster and by its own position in the cluster's content, and the number of blocks by track
     */
    private function listedBlocks(string $cues, array $wanted, int $segmentStart): array
    {
        $clusters = [];
        $counts = [];
        $blocks = 0;
        foreach (self::children($cues) as [$point, $pointStart, $pointEnd]) {
            if ($point !== self::CUE_POINT) {
                continue;
            }
            foreach (self::children($cues, $pointStart, $pointEnd) as [$id, $from, $to]) {
                if ($id !== self::CUE_TRACK_POSITIONS) {
                    continue;
                }
                $cue = self::fields($cues, $from, $to);
                $track = self::unsigned($cue[self::CUE_TRACK] ?? '');
                if (!isset($wanted[$track])) {
                    continue;
                }
                $cluster = $segmentStart + $this->offset($cue[self::CUE_CLUSTER_POSITION] ?? throw self::unusable());
                $position = $this->offset($cue[self::CUE_RELATIVE_POSITION] ?? throw self::unusable());
                if (isset($clusters[$cluster][$position]) || ++$blocks > self::MAX_BLOCKS) {
                    throw self::unusable();
                }
                $clusters[$cluster][$position] = $track;
                $counts[$track] = ($counts[$track] ?? 0) + 1;
            }
        }

        return [$clusters, $counts];
    }

    /**
     * How many blocks each track holds by the statistics mkvmerge writes into the tags.
     *
     * @return array<int, int> by track UID
     */
    private static function frameCounts(string $tags): array
    {
        $counts = [];
        foreach (self::children($tags) as [$id, $tagStart, $tagEnd]) {
            if ($id !== self::TAG) {
                continue;
            }
            $uid = null;
            $frames = null;
            foreach (self::children($tags, $tagStart, $tagEnd) as [$child, $from, $to]) {
                $fields = $child === self::TARGETS || $child === self::SIMPLE_TAG ? self::fields($tags, $from, $to) : [];
                if (isset($fields[self::TAG_TRACK_UID])) {
                    $uid = self::unsigned($fields[self::TAG_TRACK_UID]);
                }
                if (($fields[self::TAG_NAME] ?? '') === 'NUMBER_OF_FRAMES' && ctype_digit($fields[self::TAG_STRING] ?? '')) {
                    $frames = (int) $fields[self::TAG_STRING];
                }
            }
            if ($uid !== null && $frames !== null) {
                $counts[$uid] = $frames;
            }
        }

        return $counts;
    }

    /**
     * Whether the index lists every block of a track.
     *
     * As many blocks as the statistics tags count are all of them, whoever wrote the file. FFmpeg's muxer,
     * which HandBrake uses too, lists every subtitle block from time zero on; a copy it made keeps the
     * statistics of the file it was made from, so another count says nothing there. mkvmerge also lists
     * every one, but the statistics are its own, so another count speaks against the index. MakeMKV lists
     * no subtitle block.
     */
    private static function listsEveryBlock(int $listed, ?int $frames, bool $byFfmpeg, bool $byMkvmerge): bool
    {
        return $listed > 0 && ($listed === $frames || $byFfmpeg || ($byMkvmerge && $frames === null));
    }

    /**
     * Whether the film's first block has a time below zero, as in a copy cut between two keyframes.
     *
     * @param array<int, array{int, int}> $sections
     */
    private function startsBeforeZero(array $sections): bool
    {
        [$from, $end] = $sections[self::CLUSTER] ?? throw self::unusable();
        [$position] = $this->find([self::SIMPLE_BLOCK, self::BLOCK_GROUP], $from, $end);
        $block = $this->block($position);

        return $block !== null && ord($block['time'][0]) >= 0x80;
    }

    /**
     * @param array<int, array<int, int>> $clusters
     * @param array<int, array{stream: int, uid: int}> $complete
     */
    private function writeBlocks(array $clusters, array $complete, string $path, string $header, int $limit): void
    {
        $file = @fopen($path, 'xb') ?: throw self::unusable();
        try {
            self::append($file, $header);
            ksort($clusters);
            $read = 0;
            foreach ($clusters as $cluster => $positions) {
                if ($read++ % self::CLUSTERS_BETWEEN_QUESTIONS === 0 && !($this->continue)()) {
                    throw self::unusable();
                }
                $positions = array_filter($positions, static fn (int $track): bool => isset($complete[$track]));
                if ($positions === []) {
                    continue;
                }
                [$time, $blocks] = $this->cluster($cluster, $positions, min($limit, self::MAX_CLUSTER_BYTES));
                $limit -= strlen($blocks);
                self::append($file, self::element(self::CLUSTER, self::element(self::TIMESTAMP, $time) . $blocks));
            }
        } finally {
            fclose($file);
        }
    }

    /**
     * A cluster's time and the listed blocks it holds.
     *
     * FFmpeg listed only the first of several blocks of a track that start at the same time before it
     * made an exception for subtitles. It writes them next to each other, so the reading goes on from a
     * listed block for as long as track and time stay the same.
     *
     * @param array<int, int> $positions
     * @return array{string, string}
     */
    private function cluster(int $position, array $positions, int $limit): array
    {
        [$id, $start, $end] = $this->header($position);
        if ($id !== self::CLUSTER) {
            throw self::unusable();
        }
        [, $from, $to] = $this->find([self::TIMESTAMP], $start, $end);
        if ($to - $from > 8) {
            throw self::unusable();
        }
        $time = $this->read($from, $to - $from);
        ksort($positions);
        $blocks = '';
        $copied = [];
        foreach ($positions as $relative => $track) {
            $at = $start + $relative;
            if (isset($copied[$at])) {
                continue;
            }
            $first = $this->block($at);
            if ($first === null || $first['track'] !== $track) {
                throw self::unusable();
            }
            for ($block = $first; $block !== null && $block['track'] === $track && $block['time'] === $first['time']; $block = $at < $end ? $this->block($at) : null) {
                if ($block['end'] > $end || strlen($blocks) + $block['end'] - $at > $limit || ++$this->blocks > self::MAX_BLOCKS) {
                    throw self::unusable();
                }
                $blocks .= $this->read($at, $block['end'] - $at);
                $copied[$at] = true;
                $at = $block['end'];
            }
        }

        return [$time, $blocks];
    }

    /** @return array{track: int, time: string, end: int}|null null when no block lies at the position */
    private function block(int $position): ?array
    {
        [$id, $from, $end] = $this->header($position);
        if ($id !== self::SIMPLE_BLOCK && $id !== self::BLOCK_GROUP) {
            return null;
        }
        if ($id === self::BLOCK_GROUP) {
            [, $from] = $this->find([self::BLOCK], $from, $end);
        }
        $head = $this->read($from, min(11, $end - $from));
        [$track, $length] = self::number($head, 0);
        if (strlen($head) < $length + 3) {
            // No room for the time and the flags.
            throw self::unusable();
        }

        return ['track' => $track ?? 0, 'time' => substr($head, $length, 2), 'end' => $end];
    }

    /**
     * The first element of one of the given kinds from a position on.
     *
     * @param list<int> $ids
     * @return array{int, int, int} its position, and where its content starts and ends
     */
    private function find(array $ids, int $position, int $end): array
    {
        for ($seen = 0; $position < $end && $seen < self::MAX_ELEMENTS; $seen++) {
            [$id, $from, $next] = $this->header($position);
            if (in_array($id, $ids, true)) {
                return [$position, $from, $next];
            }
            $position = $next;
        }
        throw self::unusable();
    }

    /** @return array{int, int, int} the ID of the element at a position, and where its content starts and ends */
    private function header(int $position): array
    {
        $bytes = $this->read($position, min(12, $this->size - $position));
        [$id, $at] = self::number($bytes, 0, true);
        [$length, $at] = self::number($bytes, $at);
        $end = $length === null ? $this->size : $position + $at + $length;
        if ($end > $this->size) {
            throw self::unusable();
        }

        return [(int) $id, $position + $at, $end];
    }

    private function read(int $position, int $length): string
    {
        if ($position < 0 || $length < 1 || $position + $length > $this->size) {
            throw self::unusable();
        }
        $offset = $position - $this->windowStart;
        if ($offset < 0 || $offset + $length > strlen($this->window)) {
            if (fseek($this->film, $position) !== 0) {
                throw self::unusable();
            }
            $ahead = min(self::WINDOW_BYTES, $this->size - $position);
            $bytes = (string) stream_get_contents($this->film, max($length, $ahead));
            if (strlen($bytes) < $length) {
                throw self::unusable();
            }
            if ($length > self::WINDOW_BYTES) {
                return $bytes;
            }
            $this->window = $bytes;
            $this->windowStart = $position;
            $offset = 0;
        }

        return substr($this->window, $offset, $length);
    }

    /** @return \Generator<int, array{int, int, int}> each element's ID, and where its content starts and ends */
    private static function children(string $bytes, int $from = 0, ?int $to = null): \Generator
    {
        $to ??= strlen($bytes);
        while ($from < $to) {
            [$id, $at] = self::number($bytes, $from, true);
            [$length, $at] = self::number($bytes, $at);
            $from = $at + ($length ?? throw self::unusable());
            if ($from > $to) {
                throw self::unusable();
            }
            yield [(int) $id, $at, $from];
        }
    }

    /** @return array<int, string> the content of each kind of element, the first of its kind */
    private static function fields(string $bytes, int $from = 0, ?int $to = null): array
    {
        $fields = [];
        foreach (self::children($bytes, $from, $to) as [$id, $start, $end]) {
            $fields[$id] ??= substr($bytes, $start, $end - $start);
            if (count($fields) > self::MAX_ELEMENTS) {
                throw self::unusable();
            }
        }

        return $fields;
    }

    /**
     * An element ID or size: the zero bits before the first set one tell how many bytes follow.
     *
     * @return array{?int, int} the number, null for the size that says the length is unknown, and the offset after it
     */
    private static function number(string $bytes, int $at, bool $isId = false): array
    {
        $first = ord($bytes[$at] ?? throw self::unusable());
        $length = 1;
        for ($marker = 0x80; ($first & $marker) === 0; $marker >>= 1) {
            if (++$length > ($isId ? 4 : 8)) {
                throw self::unusable();
            }
        }
        $number = $isId ? $first : $first & ($marker - 1);
        for ($end = $at + $length, $at++; $at < $end; $at++) {
            $number = $number << 8 | ord($bytes[$at] ?? throw self::unusable());
        }

        return [!$isId && $number === (1 << 7 * $length) - 1 ? null : $number, $end];
    }

    /** A distance inside the film. */
    private function offset(string $bytes): int
    {
        $offset = self::unsigned($bytes);

        return $offset >= 0 && $offset < $this->size ? $offset : throw self::unusable();
    }

    /** A whole number; one past PHP's largest comes out negative, which is as good for telling IDs apart. */
    private static function unsigned(string $bytes): int
    {
        if (strlen($bytes) > 8) {
            throw self::unusable();
        }
        $number = 0;
        for ($at = 0, $length = strlen($bytes); $at < $length; $at++) {
            $number = $number << 8 | ord($bytes[$at]);
        }

        return $number;
    }

    private static function element(int $id, string $content): string
    {
        return self::id($id) . pack('J', 1 << 56 | strlen($content)) . $content;
    }

    private static function id(int $id): string
    {
        return ltrim(pack('N', $id), "\0");
    }

    /** @param resource $file */
    private static function append($file, string $bytes): void
    {
        if (@fwrite($file, $bytes) !== strlen($bytes)) {
            throw self::unusable();
        }
    }

    private static function unusable(): \UnexpectedValueException
    {
        return new \UnexpectedValueException('The film has to be read whole.');
    }
}
