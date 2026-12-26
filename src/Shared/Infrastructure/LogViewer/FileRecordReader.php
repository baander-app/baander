<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\LogViewer;

/** Leaves incomplete final records at their byte position for the next collection pass. */
final readonly class FileRecordReader
{
    public function __construct(private int $maxReadBytes = 8388608, private int $maxRecordBytes = LogNormalizer::MAX_RECORD_BYTES) {}

    public static function startsRecord(string $line): bool
    {
        return preg_match('/^\S/', $line) === 1;
    }

    /**
     * @param array<string, mixed> $checkpoint
     * @return array{records:list<array{raw:string,offset:int}>,checkpoint:array<string,mixed>,issues:list<string>}
     */
    public function read(string $path, array $checkpoint = [], bool $final = false): array
    {
        $stream = self::open($path);
        try {
            ['stat' => $stat, 'offset' => $offset, 'generation' => $generation, 'issues' => $issues] = self::resume($stream, $checkpoint);
            fseek($stream, $offset);
            $records = [];
            $pending = '';
            $pendingStart = $offset;
            $read = 0;
            $lastCommitted = $offset;
            $truncated = false;
            $lastLineComplete = true;
            while (!feof($stream) && $read < $this->maxReadBytes) {
                $line = fgets($stream, min(8193, $this->maxReadBytes - $read + 1));
                if ($line === false) {
                    break;
                }
                $read += strlen($line);
                $position = ftell($stream);
                if ($pending !== '' && self::startsRecord($line) && $lastLineComplete) {
                    $records[] = ['raw' => $pending, 'offset' => $pendingStart];
                    $lastCommitted = $position - strlen($line);
                    $pendingStart = $lastCommitted;
                    $pending = '';
                    $truncated = false;
                }
                if (!$truncated) {
                    $remaining = $this->maxRecordBytes + 1 - strlen($pending);
                    $pending .= substr($line, 0, max(0, $remaining));
                    if (strlen($line) > $remaining) {
                        $truncated = true;
                        $issues[] = 'Record exceeded retained byte limit.';
                    }
                }
                $lastLineComplete = str_ends_with($line, "\n");
            }
            if (($final && feof($stream) || $truncated && $read >= $this->maxReadBytes) && $pending !== '') {
                $records[] = ['raw' => $pending, 'offset' => $pendingStart];
                $lastCommitted = ftell($stream);
            }

            return ['records' => $records, 'checkpoint' => self::checkpointAt($stream, $stat, $lastCommitted, $generation), 'issues' => $issues |> array_unique(...) |> array_values(...)];
        } finally {
            fclose($stream);
        }
    }

    /**
     * Moves the checkpoint to the first record that starts at or after the offset, at the latest to
     * the file's last one, which may still be in writing.
     * @param array<string, mixed> $checkpoint
     * @return array{checkpoint:array<string,mixed>,skippedBytes:int,line:string,issues:list<string>} line is the first of that record
     */
    public function skip(string $path, array $checkpoint, int $offset): array
    {
        $stream = self::open($path);
        try {
            ['stat' => $stat, 'offset' => $from, 'generation' => $generation, 'issues' => $issues] = self::resume($stream, $checkpoint);
            // The last record is usually short. One longer than the retained bytes is entered near its end, as read() resumes inside one.
            foreach ([8192, $this->maxRecordBytes] as $tail) {
                $position = max($from, min($offset, $stat['size'] - $tail));
                $start = self::recordStart($stream, $position, $position === $from, $offset);
                if ($start !== null) {
                    break;
                }
            }
            $start ??= $position;
            fseek($stream, $start);
            $line = (string) fgets($stream, $this->maxRecordBytes + 1);

            return ['checkpoint' => self::checkpointAt($stream, $stat, $start, $generation), 'skippedBytes' => $start - $from, 'line' => $line, 'issues' => $issues];
        } finally {
            fclose($stream);
        }
    }

    /**
     * @param resource $stream
     * @param bool $startsLine whether the position is known to start a line
     * @return int|null the first record start at or after the offset, or else the last one between the position and the end
     */
    private static function recordStart($stream, int $position, bool $startsLine, int $offset): ?int
    {
        fseek($stream, $position);
        $start = null;
        while (($start === null || $start < $offset) && false !== ($line = fgets($stream, 8193))) {
            if ($startsLine && self::startsRecord($line)) {
                $start = ftell($stream) - strlen($line);
            }
            $startsLine = str_ends_with($line, "\n");
        }

        return $start;
    }

    /**
     * Where the checkpoint resumes as far as the file's stat tells: the start of a file that was replaced or cut since.
     * @param array<string, mixed> $checkpoint
     * @param array<int|string, int> $stat
     */
    public static function resumesAt(array $checkpoint, array $stat): int
    {
        $offset = (int) ($checkpoint['offset'] ?? 0);
        $replaced = isset($checkpoint['inode']) && ($checkpoint['inode'] !== $stat['ino'] || ($checkpoint['device'] ?? null) !== $stat['dev']);

        return $replaced || $stat['size'] < $offset ? 0 : $offset;
    }

    /** @return resource */
    private static function open(string $path)
    {
        $stream = fopen($path, 'rb');
        if ($stream === false) {
            throw new \RuntimeException('Cannot open admitted log file.');
        }

        return $stream;
    }

    /**
     * @param resource $stream
     * @param array<string, mixed> $checkpoint
     * @return array{stat:array<int|string,int>,offset:int,generation:string,issues:list<string>}
     */
    private static function resume($stream, array $checkpoint): array
    {
        $stat = fstat($stream);
        if ($stat === false) {
            throw new \RuntimeException('Cannot inspect log file.');
        }
        $offset = self::resumesAt($checkpoint, $stat);
        // A retained prefix detects copy-truncate followed by regrowth beyond the old offset. The
        // checkpoint names the length its hash covers, because a record's checkpoint can lie
        // before the offset its read hashed up to.
        $prefixHash = self::prefixHash($stream, (int) ($checkpoint['prefixLength'] ?? min($offset, 256)));
        if ($offset !== (int) ($checkpoint['offset'] ?? 0) || ($offset > 0 && isset($checkpoint['prefixHash']) && $prefixHash !== $checkpoint['prefixHash'])) {
            return ['stat' => $stat, 'offset' => 0, 'generation' => bin2hex(random_bytes(16)), 'issues' => ['File generation changed; history before the observed boundary may be unavailable.']];
        }

        return ['stat' => $stat, 'offset' => $offset, 'generation' => (string) ($checkpoint['generation'] ?? bin2hex(random_bytes(16))), 'issues' => []];
    }

    /**
     * @param resource $stream
     * @param array<int|string, int> $stat
     * @return array<string, mixed>
     */
    private static function checkpointAt($stream, array $stat, int $offset, string $generation): array
    {
        $prefixLength = min($offset, 256);

        return ['offset' => $offset, 'device' => $stat['dev'], 'inode' => $stat['ino'], 'generation' => $generation, 'prefixHash' => self::prefixHash($stream, $prefixLength), 'prefixLength' => $prefixLength];
    }

    /** @param resource $stream */
    private static function prefixHash($stream, int $length): string
    {
        fseek($stream, 0);

        return hash('xxh3', $length > 0 ? (string) fread($stream, $length) : '');
    }
}
