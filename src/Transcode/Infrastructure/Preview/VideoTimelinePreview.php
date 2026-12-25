<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Preview;

use App\Transcode\Application\Command\PrepareTimelinePreview;
use App\Catalog\Application\Dto\VideoSourceMetadata;
use App\Transcode\Application\Port\VideoTimelinePreviewPort;
use App\Transcode\Domain\ValueObject\ColorSpace;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

final readonly class VideoTimelinePreview implements VideoTimelinePreviewPort
{
    /** @param int $turnSeconds how long one message may work on a sheet: other messages wait for the same consumer */
    public function __construct(
        private MessageBusInterface $bus,
        private string $cacheDirectory,
        private int $turnSeconds = 5,
    ) {
    }

    /** A disc title has no preview: the preview decoder opens library files, not a disc title input. */
    public function describe(VideoSourceMetadata $source): array
    {
        if ($source->discTitle !== null) {
            return self::unavailable();
        }
        try {
            return $this->describeAvailable($source);
        } catch (\Throwable) {
            return self::unavailable();
        }
    }

    /** @return array<string, mixed> */
    private static function unavailable(): array
    {
        return [
            'state' => 'unavailable',
            'url' => null,
            'interval' => 0.0,
            'width' => TimelinePreviewSheet::WIDTH,
            'height' => TimelinePreviewSheet::HEIGHT,
            'columns' => TimelinePreviewSheet::COLUMNS,
            'count' => 0,
        ];
    }

    /** @return array<string, mixed> */
    private function describeAvailable(VideoSourceMetadata $source): array
    {
        $duration = $source->duration ?? 0.0;
        $origin = $source->sourceTimestampOrigin ?? $source->containerStartTime ?? 0.0;
        $count = is_finite($duration) && $duration > 0.0 ? TimelinePreviewSheet::cells($duration) : 0;
        $identity = self::cacheIdentity($source);
        if (is_file($this->path($identity, 'cancelled'))) {
            throw new \RuntimeException('Timeline preview was cancelled.');
        }
        $image = $this->path($identity, 'jpg');
        $state = $count === 0 || $source->videoStreamIndex === null ? 'unavailable' : (is_file($image) ? 'ready' : 'pending');
        if ($state === 'pending') {
            $this->directory();
            $this->prune();
            $marker = $this->path($identity, 'pending');
            $failed = $this->path($identity, 'failed');
            if (is_file($failed) && (int) filemtime($failed) >= time() - 300) {
                $state = 'failed';
            } elseif (!is_file($marker) && count(glob($this->cacheDirectory . '/*.pending') ?: []) >= 256) {
                throw new \RuntimeException('Timeline preview queue is full.');
            } elseif (($claim = @fopen($marker, 'x')) !== false) {
                fclose($claim);
                $colours = ColorSpace::fromArray($source->colorSpace ?? []);
                $command = new PrepareTimelinePreview(
                    $source->filePath,
                    $identity,
                    $duration,
                    $origin,
                    $source->hash,
                    $source->videoStreamIndex ?? 0,
                    $colours->isHdr() ? $colours->jsonSerialize() : null,
                );
                try {
                    $this->queue($command);
                } catch (\Throwable) {
                    $state = 'failed';
                }
            }
        }

        return [
            'state' => $state,
            'url' => $state === 'ready' ? '/api/videos/' . $source->publicId . '/timeline-preview' : null,
            'interval' => $count > 0 ? $duration / $count : 0.0,
            'width' => TimelinePreviewSheet::WIDTH,
            'height' => TimelinePreviewSheet::HEIGHT,
            'columns' => TimelinePreviewSheet::COLUMNS,
            'count' => $count,
        ];
    }

    public function image(VideoSourceMetadata $source): ?string
    {
        if ($source->discTitle !== null) {
            return null;
        }
        $path = $this->path(self::cacheIdentity($source), 'jpg');

        return is_file($path) && !is_file($this->path(self::cacheIdentity($source), 'cancelled')) ? $path : null;
    }

    public function prepare(PrepareTimelinePreview $command): void
    {
        if (
            !is_finite($command->duration) || $command->duration <= 0.0 || !is_finite($command->origin)
            || $command->videoStreamIndex < 0 || !self::describesCurrentFile($command)
        ) {
            return;
        }
        $this->directory();
        $identity = $command->identity;
        $lock = fopen($this->path($identity, 'lock'), 'c');
        if ($lock === false) {
            throw new \RuntimeException('Cannot lock timeline preview.');
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            return;
        }
        touch($this->path($identity, 'lock'));
        $cancelled = $this->path($identity, 'cancelled');
        $finished = true;
        try {
            if (is_file($cancelled) || is_file($this->path($identity, 'jpg'))) {
                return;
            }
            $finished = new TimelinePreviewSheet($command, $this->cacheDirectory . '/' . $identity)->draw(
                $this->turnSeconds,
                static fn (): bool => !is_file($cancelled) && self::describesCurrentFile($command),
            );
            @unlink($this->path($identity, 'failed'));
            $this->prune();
        } catch (\Throwable $error) {
            touch($this->path($identity, 'failed'));
            throw $error;
        } finally {
            if ($finished) {
                @unlink($this->path($identity, 'pending'));
            } else {
                touch($this->path($identity, 'pending'));
            }
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        if (!$finished) {
            // Queued after the lock is free: another consumer can take the message at once.
            $this->queue($command);
        }
    }

    private function queue(PrepareTimelinePreview $command): void
    {
        try {
            $this->bus->dispatch($command, [new TransportNamesStamp(['async'])]);
        } catch (\Throwable $error) {
            @unlink($this->path($command->identity, 'pending'));
            throw $error;
        }
    }

    public static function cacheIdentity(VideoSourceMetadata $source): string
    {
        return self::identity(
            $source->filePath,
            $source->duration ?? 0.0,
            $source->sourceTimestampOrigin ?? $source->containerStartTime ?? 0.0,
            $source->hash,
            $source->videoStreamIndex ?? 0,
        );
    }

    public static function removeCachedSource(string $cacheDirectory, string $identity): void
    {
        if (preg_match('/^[a-f0-9]{32}$/D', $identity) !== 1 || !is_dir($cacheDirectory)) {
            return;
        }
        touch($cacheDirectory . '/' . $identity . '.cancelled');
        $lock = fopen($cacheDirectory . '/' . $identity . '.lock', 'c');
        if ($lock === false) {
            throw new \RuntimeException('Cannot lock timeline preview cleanup.');
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new \RuntimeException('Cannot acquire timeline preview cleanup lock.');
            }
            foreach (glob($cacheDirectory . '/' . $identity . '.*') ?: [] as $file) {
                if (!str_ends_with($file, '.lock') && !str_ends_with($file, '.cancelled')) {
                    @unlink($file);
                }
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private static function describesCurrentFile(PrepareTimelinePreview $command): bool
    {
        return self::identity($command->path, $command->duration, $command->origin, $command->sourceHash, $command->videoStreamIndex)
            |> (static fn (string $identity): bool => hash_equals($identity, $command->identity));
    }

    private static function identity(
        string $path,
        float $duration,
        float $origin,
        string $sourceHash,
        int $videoStreamIndex,
    ): string {
        clearstatcache(true, $path);
        $stat = @stat($path);

        return hash(
            'xxh128',
            json_encode(
                [
                    $path,
                    $stat === false ? null : [
                        $stat['ino'],
                        $stat['size'],
                        $stat['mtime'],
                        $stat['ctime'],
                    ],
                    $duration,
                    $origin,
                    $sourceHash,
                    $videoStreamIndex,
                ],
                JSON_THROW_ON_ERROR,
            ),
        );
    }

    private function directory(): void
    {
        if (
            !is_dir($this->cacheDirectory)
            && !@mkdir($this->cacheDirectory, 0700, true)
            && !is_dir($this->cacheDirectory)
        ) {
            throw new \RuntimeException('Cannot create timeline preview cache.');
        }
    }

    private function path(string $identity, string $extension): string
    {
        return $this->cacheDirectory . '/' . $identity . '.' . $extension;
    }

    private function prune(): void
    {
        $images = glob($this->cacheDirectory . '/*.jpg') ?: [];
        usort($images, static fn(string $a, string $b): int => filemtime($b) <=> filemtime($a));
        foreach ($images as $index => $image) {
            if ($index >= 64 || (int) filemtime($image) < time() - 86400) {
                @unlink($image);
            }
        }
        foreach (glob($this->cacheDirectory . '/*') ?: [] as $file) {
            $lifetime = str_ends_with($file, '.pending') ? 600 : 86400;
            // The pictures of an unfinished sheet go together: they are as old as the last work on it.
            $dated = str_ends_with($file, '.jpeg') ? substr($file, 0, -strlen('.000.jpeg')) . '.lock' : $file;
            if (!str_ends_with($file, '.jpg') && (int) @filemtime($dated) < time() - $lifetime) {
                @unlink($file);
            }
        }
    }
}
