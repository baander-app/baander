<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\LogViewer\Agent;

use App\Shared\Infrastructure\LogViewer\FileRecordReader;
use App\Shared\Infrastructure\LogViewer\LogNormalizer;

/**
 * Finds the unread records that retention would drop again. It drops the oldest first, whichever
 * file they came from, so the walk goes back from the end of all files at once: each step extends
 * the file whose kept part starts with the newest record, until the capacity is used up.
 */
final class Backlog
{
    /** The parts of the capacity one step takes: the order between files is exact to one of them for each file. */
    private const int STEPS = 256;

    /** @var array<string, array{writtenAt:string,checkpoint:array<string,mixed>,from:int,start:int}> by path */
    private array $files = [];
    /** @var array<string, array{writtenAt:string,bytes:int}> by source ID */
    private array $archives = [];
    private int $unread = 0;

    public function __construct(private readonly int $capacity, private readonly FileRecordReader $reader = new FileRecordReader())
    {
    }

    /**
     * @param array<int|string, int> $stat
     * @param array<string, mixed> $checkpoint
     */
    public function addFile(string $path, array $stat, array $checkpoint): void
    {
        $from = FileRecordReader::resumesAt($checkpoint, $stat);
        if ($from < $stat['size']) {
            $this->files[$path] = ['writtenAt' => self::time($stat['mtime']), 'checkpoint' => $checkpoint, 'from' => $from, 'start' => $stat['size']];
            $this->unread += $stat['size'] - $from;
        }
    }

    /** @param array<string, string> $members the unread members' names by their source IDs */
    public function addArchive(string $path, int $writtenAt, array $members): void
    {
        foreach (self::expandedBytes($path, $members) as $sourceId => $bytes) {
            $this->archives[$sourceId] = ['writtenAt' => self::time($writtenAt), 'bytes' => $bytes];
            $this->unread += $bytes;
        }
    }

    /**
     * An archive member has no position to start at, so it is kept or skipped whole. Its archive's
     * time of writing bounds its records from above only: it takes no room from the files, just
     * from the archives written before it.
     * @return array{files:array<string,array{checkpoint:array<string,mixed>,skippedBytes:int,line:string,issues:list<string>}>,archives:array<string,int>} what to skip, by path and by source ID
     */
    public function excess(): array
    {
        $excess = ['files' => [], 'archives' => []];
        if ($this->unread <= $this->capacity) {
            return $excess;
        }
        $queue = new \SplPriorityQueue();
        foreach ($this->files + $this->archives as $key => $item) {
            $queue->insert($key, $item['writtenAt']);
        }
        $room = $this->capacity;
        $archived = 0;
        while ($room > 0 && !$queue->isEmpty()) {
            $key = $queue->extract();
            if (isset($this->archives[$key])) {
                if ($archived < $room) {
                    $archived += $this->archives[$key]['bytes'];
                } else {
                    $excess['archives'][$key] = $this->archives[$key]['bytes'];
                }
                continue;
            }
            $file = $this->files[$key];
            $start = max($file['from'], $file['start'] - min($room, intdiv($this->capacity, self::STEPS)));
            $room -= $file['start'] - $start;
            $this->files[$key]['start'] = $start;
            if ($start > $file['from'] && null !== ($skip = $this->skip($key))) {
                // A record without a time of its own takes the present one, which leaves its file first in the order.
                $queue->insert($key, new LogNormalizer()->normalize($skip['line'])['timestamp']);
            }
        }
        foreach ($queue as $key) {
            if (isset($this->archives[$key])) {
                $excess['archives'][$key] = $this->archives[$key]['bytes'];
            } elseif (null !== ($skip = $this->skip($key)) && $skip['skippedBytes'] > 0) {
                $excess['files'][$key] = $skip;
            }
        }

        return $excess;
    }

    /** @return array{checkpoint:array<string,mixed>,skippedBytes:int,line:string,issues:list<string>}|null null for a file that cannot be read, which its collection reports */
    private function skip(string $path): ?array
    {
        try {
            return $this->reader->skip($path, $this->files[$path]['checkpoint'], $this->files[$path]['start']);
        } catch (\RuntimeException) {
            return null;
        }
    }

    /**
     * The sizes the archive declares; its collection checks them.
     * @param array<string, string> $members
     * @return array<string, int>
     */
    private static function expandedBytes(string $path, array $members): array
    {
        if (!str_ends_with(strtolower($path), '.zip')) {
            // A gzip stream ends with its expanded length.
            $length = (string) file_get_contents($path, offset: max(0, (int) filesize($path) - 4));

            return array_map(static fn (): int => 4 === strlen($length) ? unpack('V', $length)[1] : 0, $members);
        }
        $zip = new \ZipArchive();
        if (true !== $zip->open($path, \ZipArchive::RDONLY)) {
            return [];
        }
        $bytes = array_map(static fn (string $member): int => $zip->statName($member)['size'] ?? 0, $members);
        $zip->close();

        return $bytes;
    }

    /** In the form of a record's timestamp, so that both compare as strings. */
    private static function time(int $timestamp): string
    {
        return gmdate('Y-m-d\TH:i:s.000000\Z', $timestamp);
    }
}
