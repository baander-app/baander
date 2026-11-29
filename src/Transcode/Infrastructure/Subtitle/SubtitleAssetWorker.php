<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Subtitle;

use App\Transcode\Application\Command\PrepareSubtitleAsset;
use App\Transcode\Infrastructure\FFmpeg\FFmpegArguments;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class SubtitleAssetWorker
{
    public function __construct(private string $ffmpegPath = '/usr/bin/ffmpeg') {}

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
        try {
            if (!self::sourceUnchanged($data, $source)) {
                throw new \RuntimeException('The authorized subtitle source changed.');
            }
            if (is_file($output)) {
                return '';
            }
            $arguments = FFmpegArguments::subtitleAssetExtraction(
                $source,
                $data['streamIndex'],
                $temporary,
                $data['format'],
                $data['codec'],
                $data['sidecar'],
                $data['origin'],
                $this->ffmpegPath,
            );
            if ($data['sidecar'] && $data['codec'] === 'webvtt') {
                // Native cue settings (position, line, align) must survive unchanged.
                if (!copy($source, $temporary)) {
                    throw new \RuntimeException('Unable to copy WebVTT sidecar.');
                }
                $result = ['code' => 0];
            } else {
                $continue = static function () use ($temporary, $data, $source): bool {
                    clearstatcache(true, $temporary);
                    return (!is_file($temporary) || filesize($temporary) <= SubtitleAssetPreparation::MAX_BYTES)
                        && self::sourceUnchanged($data, $source);
                };
                $result = ProcessExecutor::exec($arguments, 120, $continue);
            }
            if ($result['code'] !== 0 || !is_file($temporary)
                || filesize($temporary) >= SubtitleAssetPreparation::MAX_BYTES || filesize($temporary) === 0) {
                throw new \RuntimeException('Subtitle extraction failed or exceeded its limit.');
            }
            if (!self::sourceUnchanged($data, $source)) {
                throw new \RuntimeException('Subtitle source changed during extraction.');
            }
            $header = file_get_contents($temporary, length: 4096);
            $valid = match ($data['format']) {
                'vtt' => is_string($header) && preg_match('/^(?:\xEF\xBB\xBF)?WEBVTT(?:[ \t][^\r\n]*)?(?:\r\n|\r|\n|$)/', $header) === 1,
                'ass' => is_string($header) && str_contains($header, '[Script Info]'),
                'font' => is_string($header) && in_array(substr($header, 0, 4), ["\0\1\0\0", 'OTTO', 'ttcf', 'true', 'wOFF', 'wOF2'], true),
                default => false,
            };
            if (!$valid || !rename($temporary, $output)) {
                throw new \RuntimeException('Subtitle output failed validation.');
            }
            return json_encode(['path' => $output], JSON_THROW_ON_ERROR);
        } catch (\Throwable $error) {
            touch($output . '.failed');
            throw $error;
        } finally {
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
     * @param array<string, mixed> $data
     * @phpstan-impure
     */
    private static function sourceUnchanged(array $data, string $source): bool
    {
        return hash_equals($data['sourceIdentity'], SubtitleAssetPreparation::fingerprint($source))
            && hash_equals($data['videoSourceIdentity'] ?? $data['sourceIdentity'], SubtitleAssetPreparation::fingerprint($data['videoSource'] ?? $source));
    }

}
