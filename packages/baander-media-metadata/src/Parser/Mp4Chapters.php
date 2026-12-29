<?php

declare(strict_types=1);

namespace Baander\MediaMetadata\Parser;

use Baander\MediaMetadata\Model\Chapter;

/** Reads the chapters of an MP4 file: a text track that the audio track refers to, or the list in the `chpl` atom. */
final readonly class Mp4Chapters
{
    private const int MAX_CHAPTERS = 10000;
    private const int MAX_TITLE_BYTES = 65537;

    /** The unit of time in a `chpl` atom is 100 ns. */
    private const int LIST_TIMESCALE = 10_000_000;

    public function __construct(private Mp4Atoms $atoms)
    {
    }

    /**
     * A track can refer to a second one that holds a picture for each chapter; only the one with text has titles.
     *
     * @param list<array{type: string, start: int, end: int}> $tracks
     *
     * @return list<Chapter>
     */
    public function ofTracks(array $tracks): array
    {
        $ids = array_map($this->trackId(...), $tracks);
        foreach ($tracks as $track) {
            foreach ($this->numbers($this->atoms->find($track, 'tref', 'chap')) as $id) {
                $index = array_search($id, $ids, true);
                $chapters = $index === false ? [] : $this->ofTextTrack($tracks[$index]);
                if ($chapters !== []) {
                    return $chapters;
                }
            }
        }

        return [];
    }

    /**
     * @param array{type: string, start: int, end: int} $atom a `chpl` atom
     *
     * @return list<Chapter>
     */
    public function ofList(array $atom): array
    {
        $data = $this->atoms->read($atom['start'], $atom['end'] - $atom['start']);
        // Version 1 has a reserved byte and a count of 32 bits, version 0 a count of 8.
        $offset = ($data[0] ?? "\0") === "\0" ? 5 : 9;
        $beginnings = [];
        while ($offset + 9 <= strlen($data) && count($beginnings) < self::MAX_CHAPTERS) {
            $length = ord($data[$offset + 8]);
            $title = substr($data, $offset + 9, $length);
            $beginnings[] = [self::text($title), unpack('J', $data, $offset)[1] / self::LIST_TIMESCALE];
            $offset += 9 + $length;
        }

        return Chapter::fromBeginnings($beginnings);
    }

    /** @param array{type: string, start: int, end: int} $track */
    private function trackId(array $track): ?int
    {
        $header = $this->numbers($this->atoms->find($track, 'tkhd'));
        $version = ($header[0] ?? 0) >> 24;

        return $header[$version === 1 ? 5 : 3] ?? null;
    }

    /**
     * Each sample is one title, and its duration is that of the chapter.
     *
     * @param array{type: string, start: int, end: int} $track
     *
     * @return list<Chapter>
     */
    private function ofTextTrack(array $track): array
    {
        $handler = $this->atoms->find($track, 'mdia', 'hdlr');
        $samples = $this->atoms->find($track, 'mdia', 'minf', 'stbl');
        $scale = $this->timescale($track);
        if ($handler === null || $samples === null || $scale === 0 || $this->atoms->read($handler['start'] + 8, 4) !== 'text') {
            return [];
        }

        $places = $this->samplePlaces($samples);
        $chapters = [];
        $start = 0;
        // Runs of samples with one duration: a count and the duration.
        foreach (array_slice($this->numbers($this->atoms->find($samples, 'stts')), 2) |> self::pairs(...) as [$count, $duration]) {
            for (; $count > 0 && isset($places[count($chapters)]); --$count) {
                [$offset, $size] = $places[count($chapters)];
                $data = $this->atoms->read($offset, min($size, self::MAX_TITLE_BYTES));
                $title = strlen($data) < 2 ? '' : substr($data, 2, unpack('n', $data)[1]);
                $chapters[] = new Chapter(self::text($title), $start / $scale, ($start + $duration) / $scale);
                $start += $duration;
            }
        }

        return $chapters;
    }

    /** @param array{type: string, start: int, end: int} $track */
    private function timescale(array $track): int
    {
        $header = $this->numbers($this->atoms->find($track, 'mdia', 'mdhd'));
        $version = ($header[0] ?? 0) >> 24;

        return $header[$version === 1 ? 5 : 3] ?? 0;
    }

    /**
     * The offset and the size of each sample. The file lists the offsets of chunks and how many samples each run of
     * chunks holds.
     *
     * @param array{type: string, start: int, end: int} $samples
     *
     * @return list<array{int, int}>
     */
    private function samplePlaces(array $samples): array
    {
        $sizes = $this->numbers($this->atoms->find($samples, 'stsz'));
        $runs = array_chunk(array_slice($this->numbers($this->atoms->find($samples, 'stsc')), 2), 3);
        $heldFrom = array_column($runs, 1, 0);
        $long = $this->atoms->find($samples, 'co64');
        $offsets = array_slice($this->numbers($long ?? $this->atoms->find($samples, 'stco')), 2);
        if ($long !== null) {
            $offsets = array_map(static fn (array $pair): int => $pair[0] << 32 | $pair[1], self::pairs($offsets));
        }

        $places = [];
        $held = 0;
        foreach ($offsets as $chunk => $offset) {
            $held = $heldFrom[$chunk + 1] ?? $held;
            for ($sample = 0; $sample < $held && count($places) < min($sizes[2] ?? 0, self::MAX_CHAPTERS); ++$sample) {
                $size = ($sizes[1] ?? 0) ?: $sizes[3 + count($places)] ?? 0;
                $places[] = [$offset, $size];
                $offset += $size;
            }
        }

        return $places;
    }

    /**
     * The numbers of 32 bits that an atom holds, its version and flags being the first.
     *
     * @param array{type: string, start: int, end: int}|null $atom
     *
     * @return list<int>
     */
    private function numbers(?array $atom): array
    {
        if ($atom === null) {
            return [];
        }
        $data = $this->atoms->read($atom['start'], min($atom['end'] - $atom['start'], 12 * self::MAX_CHAPTERS));

        return array_values(unpack('N*', $data) ?: []);
    }

    /**
     * @param list<int> $numbers
     *
     * @return list<array{int, int}>
     */
    private static function pairs(array $numbers): array
    {
        return array_chunk(array_slice($numbers, 0, count($numbers) & ~1), 2);
    }

    private static function text(string $title): string
    {
        $isUtf16 = str_starts_with($title, "\xFE\xFF") || str_starts_with($title, "\xFF\xFE");

        return ($isUtf16 ? mb_convert_encoding($title, 'UTF-8', 'UTF-16') : mb_scrub($title, 'UTF-8')) |> trim(...);
    }
}
