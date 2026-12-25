<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Subtitle;

use App\Transcode\Application\Command\PrepareSubtitleAsset;
use App\Transcode\Infrastructure\FFmpeg\FFmpegArguments;
use App\Transcode\Infrastructure\FFmpeg\ListedSubtitleExtraction;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

final readonly class SubtitleAssetWorker
{
    /** Below the async transport's one-hour redelivery timeout, after which another worker would take the message. */
    public const int LONGEST_SECONDS = 3000;

    private const int SHORTEST_SECONDS = 120;

    /**
     * For reading the blocks a film's index lists, and again for FFmpeg. With two such readings before the
     * longest extraction a message still ends within the hour.
     */
    private const int LISTED_SECONDS = 120;

    /** What a slow disk or a network share reads in a second: a Matroska stream's cues lie all along the file. */
    private const int SLOWEST_READ = 10_000_000;

    public function __construct(private string $ffmpegPath = '/usr/bin/ffmpeg') {}

    /** How long an extraction may take, in seconds, for the bytes it has to read. */
    public static function timeLimit(int $sourceBytes): int
    {
        $reading = intdiv($sourceBytes, self::SLOWEST_READ);

        return min(self::LONGEST_SECONDS, max(self::SHORTEST_SECONDS, $reading));
    }

    #[AsMessageHandler(fromTransport: 'async', sign: true)]
    public function __invoke(PrepareSubtitleAsset $command): void
    {
        $this->handle($command->payload);
    }

    public function handle(string $payload): string
    {
        $data = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
        $source = $data['source'];
        $output = $data['output'];
        $temporary = $output . '.part-' . bin2hex(random_bytes(8));
        $lock = fopen($output . '.lock', 'c');
        if ($lock === false) {
            throw new \RuntimeException('Unable to open subtitle worker lease.');
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            return '';
        }
        $alongside = self::lease($data['alongside'] ?? []);
        $selected = ['streamIndex' => $data['streamIndex'], 'format' => $data['format'], 'temporary' => $temporary];
        $listed = false;
        try {
            if (!self::sourceUnchanged($data, $source)) {
                throw new \RuntimeException('The authorized subtitle source changed.');
            }
            if (is_file($output)) {
                return '';
            }
            if ($data['sidecar'] && $data['codec'] === 'webvtt') {
                // Native cue settings (position, line, align) must survive unchanged.
                if (!copy($source, $temporary)) {
                    throw new \RuntimeException('Unable to copy WebVTT sidecar.');
                }
                $result = ['code' => 0, 'error' => ''];
            } elseif ($this->extractListed($data, [$selected])) {
                $listed = true;
                $result = ['code' => 0, 'error' => ''];
            } else {
                $continue = static function () use ($temporary, $data, $source): bool {
                    clearstatcache(true, $temporary);
                    return (!is_file($temporary) || filesize($temporary) <= SubtitleAssetPreparation::MAX_BYTES)
                        && self::sourceUnchanged($data, $source);
                };
                $extract = fn (array $alongside): array => ProcessExecutor::exec(FFmpegArguments::subtitleAssetExtraction(
                    $source,
                    $data['streamIndex'],
                    $temporary,
                    $data['format'],
                    $data['codec'],
                    $data['sidecar'],
                    $data['origin'],
                    $this->ffmpegPath,
                    array_map(static fn (array $other): array => ['streamIndex' => $other['streamIndex'], 'format' => $other['format'], 'path' => $other['temporary']], $alongside),
                ), self::timeLimit((int) filesize($source)), $continue);
                $result = $extract($alongside);
                if ($result['code'] !== 0 && $alongside !== [] && !ProcessExecutor::reachedDeadline($result['error']) && $continue()) {
                    // FFmpeg may have failed on a stream that nobody selected.
                    self::release($alongside, $data['leaseToken'] ?? null);
                    $alongside = [];
                    $result = $extract([]);
                }
            }
            if (ProcessExecutor::reachedDeadline($result['error'])) {
                // A retry would read the whole source again; the next viewer who selects the track asks for one.
                throw new UnrecoverableMessageHandlingException('Subtitle extraction ran out of time.');
            }
            if ($result['code'] !== 0 || !is_file($temporary)
                || filesize($temporary) >= SubtitleAssetPreparation::MAX_BYTES || filesize($temporary) === 0) {
                throw new \RuntimeException('Subtitle extraction failed or exceeded its limit.');
            }
            if (!self::sourceUnchanged($data, $source)) {
                throw new \RuntimeException('Subtitle source changed during extraction.');
            }
            if (!self::publish($temporary, $output, $data['format'])) {
                throw new \RuntimeException('Subtitle output failed validation.');
            }
            if ($listed) {
                // Someone waits for the selected track, which now has its name. The others follow; one whose
                // blocks the index does not list is read from the whole film when somebody selects it.
                $this->extractListed($data, $alongside);
            }
            foreach ($alongside as $other) {
                self::publish($other['temporary'], $other['path'], $other['format']);
            }
            return json_encode(['path' => $output], JSON_THROW_ON_ERROR);
        } catch (\Throwable $error) {
            touch($output . '.failed');
            throw $error;
        } finally {
            self::release($alongside, $data['leaseToken'] ?? null);
            if (isset($data['leaseToken']) && @file_get_contents($output . '.pending') === $data['leaseToken']) {
                @unlink($output . '.pending');
            }
            flock($lock, LOCK_UN);
            fclose($lock);
            @unlink($temporary);
            if ($data['sidecar']) {
                @unlink($source);
            }
        }
    }

    /**
     * Writes text tracks without reading the video whole, where its index lists their blocks.
     *
     * @param array<string, mixed> $data
     * @param list<array{streamIndex: int, format: string, temporary: string, ...}> $outputs
     */
    private function extractListed(array $data, array $outputs): bool
    {
        $start = $data['start'] ?? null;
        if ($start === null || $data['sidecar'] || $data['format'] === 'font') {
            return false;
        }
        $deadline = hrtime(true) + self::LISTED_SECONDS * 1_000_000_000;

        return ListedSubtitleExtraction::extract(
            $data['source'],
            array_map(static fn (array $output): array => ['streamIndex' => $output['streamIndex'], 'format' => $output['format'], 'path' => $output['temporary']], $outputs),
            $start,
            $this->ffmpegPath,
            self::LISTED_SECONDS,
            static fn (): bool => hrtime(true) < $deadline && self::sourceUnchanged($data, $data['source']),
        );
    }

    /**
     * The other outputs of one reading that no worker is writing, each with its lease and a file to write.
     *
     * @param list<array{streamIndex: int, format: string, path: string}> $outputs
     * @return list<array{streamIndex: int, format: string, path: string, temporary: string, lock: resource}>
     */
    private static function lease(array $outputs): array
    {
        $leased = [];
        foreach ($outputs as $output) {
            $lock = fopen($output['path'] . '.lock', 'c');
            if ($lock === false) {
                continue;
            }
            clearstatcache(true, $output['path']);
            if (!flock($lock, LOCK_EX | LOCK_NB) || is_file($output['path'])) {
                fclose($lock);
                continue;
            }
            $leased[] = [...$output, 'temporary' => $output['path'] . '.part-' . bin2hex(random_bytes(8)), 'lock' => $lock];
        }

        return $leased;
    }

    /** @param list<array{path: string, temporary: string, lock: resource, ...}> $leased */
    private static function release(array $leased, ?string $leaseToken): void
    {
        foreach ($leased as $output) {
            if ($leaseToken !== null && @file_get_contents($output['path'] . '.pending') === $leaseToken) {
                @unlink($output['path'] . '.pending');
            }
            fclose($output['lock']);
            @unlink($output['temporary']);
        }
    }

    /** Whether the file holds what its format promises within the size limit, and now stands at the output path. */
    private static function publish(string $temporary, string $output, string $format): bool
    {
        clearstatcache(true, $temporary);
        $bytes = is_file($temporary) ? (int) filesize($temporary) : 0;
        if ($bytes === 0 || $bytes >= SubtitleAssetPreparation::MAX_BYTES) {
            return false;
        }
        $header = (string) file_get_contents($temporary, length: 4096);
        $valid = match ($format) {
            'vtt' => preg_match('/^(?:\xEF\xBB\xBF)?WEBVTT(?:[ \t][^\r\n]*)?(?:\r\n|\r|\n|$)/', $header) === 1,
            'ass' => str_contains($header, '[Script Info]'),
            'font' => in_array(substr($header, 0, 4), ["\0\1\0\0", 'OTTO', 'ttcf', 'true', 'wOFF', 'wOF2'], true),
            default => false,
        };

        return $valid && rename($temporary, $output);
    }

    /**
     * @param array<string, mixed> $data
     * @phpstan-impure
     */
    private static function sourceUnchanged(array $data, string $source): bool
    {
        return hash_equals($data['sourceIdentity'], SubtitleAssetPreparation::fingerprint($source))
            && hash_equals($data['videoSourceIdentity'] ?? $data['sourceIdentity'], SubtitleAssetPreparation::fingerprint($data['videoSource'] ?? $source));
    }

}
