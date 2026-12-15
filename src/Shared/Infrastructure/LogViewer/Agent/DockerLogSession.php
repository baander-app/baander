<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\LogViewer\Agent;

/** Keeps an oversized catch-up response open across bounded collector cycles. */
final class DockerLogSession
{
    private readonly \Generator $chunks;
    private readonly DockerFrameDecoder $frames;
    private readonly DockerRecords $records;
    private bool $started = false;
    private bool $advance = false;
    private bool $settled = false;
    private ?string $latestTimestamp = null;

    public function __construct(DockerClient $client, string $path, private readonly bool $tty, float $readTimeout = 0.0)
    {
        $this->chunks = $client->chunks($path, $readTimeout);
        $this->frames = new DockerFrameDecoder();
        $this->records = new DockerRecords();
    }

    /** @param callable(array{stream:string,timestamp:string,raw:string,checkpointTimestamp:string}):void $consume */
    public function collect(callable $consume, int $byteBudget = 16777216, float $seconds = 1.0): bool
    {
        $bytes = 0;
        $this->settled = false;
        $deadline = microtime(true) + $seconds;
        do {
            if (!$this->started) {
                $this->chunks->rewind();
                $this->started = true;
            } elseif ($this->advance) {
                $this->chunks->next();
            }
            if (!$this->chunks->valid()) {
                if (!$this->tty) {
                    $this->frames->finish();
                }
                $this->emit($this->records->finish(), $consume);
                return true;
            }
            $chunk = $this->chunks->current();
            // The generator stays parked on the chunk it yielded until next() resumes it, so every
            // chunk counts as consumed, the empty one too: a session whose first window expired
            // would otherwise re-read that parked empty chunk forever without reading the stream.
            $this->advance = true;
            if ('' === $chunk) {
                // A followed window expired without data: the drain for this cycle ends here,
                // leaving the stream open for the next one.
                $this->settled = true;
                break;
            }
            $bytes += strlen($chunk);
            $frames = $this->tty ? [['stream' => 'stdout', 'data' => $chunk]] : $this->frames->push($chunk);
            $this->emit($this->records->feed($frames), $consume);
        } while ($bytes < $byteBudget && microtime(true) < $deadline);
        // A followed window ends without an EOF, so the line held for a possible continuation is
        // delivered now rather than waiting for the next one to arrive.
        $this->emit($this->records->settle(), $consume);

        return false;
    }
    /** True when the last drain ended on an expired window rather than backlog pressure: the stream is live and current. */
    public function settled(): bool
    {
        return $this->settled;
    }

    public function checkpointTimestamp(): ?string
    {
        $timestamp = $this->records->earliestPendingTimestamp() ?? $this->latestTimestamp;
        $unread = $this->unreadTimestamp();

        return null === $timestamp || null === $unread ? $timestamp : min($timestamp, $unread);
    }

    /**
     * The earliest timestamp still to reach the consumer: a held line, a partial line, or a frame
     * whose timestamp prefix has arrived. A frame whose prefix has not arrived counts as one not
     * yet received.
     */
    private function unreadTimestamp(): ?string
    {
        $timestamps = array_filter([$this->records->earliestPendingTimestamp(), $this->tty ? null : $this->frames->incompleteFrameTimestamp()]);

        return [] === $timestamps ? null : min($timestamps);
    }

    /**
     * Each record carries the earliest timestamp among itself and every record still to be
     * stored after it, so a resume from its checkpoint re-delivers whatever followed it. Docker
     * interleaves stdout and stderr, so a later record can carry an earlier timestamp.
     * @param list<array{stream:string,timestamp:string,raw:string}> $records
     * @param callable(array{stream:string,timestamp:string,raw:string,checkpointTimestamp:string}):void $consume
     */
    private function emit(array $records, callable $consume): void
    {
        $watermarks = [];
        $watermark = $this->unreadTimestamp();
        for ($position = count($records) - 1; $position >= 0; --$position) {
            $timestamp = $records[$position]['timestamp'];
            $watermark = null === $watermark ? $timestamp : min($watermark, $timestamp);
            $watermarks[$position] = $watermark;
        }
        foreach ($records as $position => $record) {
            $this->latestTimestamp = null === $this->latestTimestamp ? $record['timestamp'] : max($this->latestTimestamp, $record['timestamp']);
            $record['checkpointTimestamp'] = $watermarks[$position];
            $consume($record);
        }
    }

}
