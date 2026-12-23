<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Subtitle;

use App\Catalog\Application\Dto\VideoSubtitleAsset;
use App\Library\Application\Port\LibraryMediaFilesInterface;
use App\Shared\Application\Service\TextFileDecoder;
use App\Transcode\Application\Command\PrepareSubtitleAsset;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;
use App\Transcode\Application\Port\SubtitleAssetPreparationPort;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class SubtitleAssetPreparation implements SubtitleAssetPreparationPort
{
    public const int MAX_BYTES = 16 * 1024 * 1024;

    public function __construct(
        private MessageBusInterface $bus,
        private LibraryMediaFilesInterface $files,
        #[Autowire('%kernel.cache_dir%/subtitle-assets')]
        private string $directory,
    ) {}

    /** @phpstan-impure */
    public function prepare(VideoSubtitleAsset $asset, ?string $format = null): ?string
    {
        // The extraction worker opens the video source as a library file, which a disc title is not.
        if ($asset->source->discTitle !== null) {
            throw new \RuntimeException('A disc title has no subtitle to prepare.');
        }
        $format ??= $asset->sourceKind === 'font' ? 'font' : (in_array($asset->codec, ['ass', 'ssa'], true) ? 'ass' : 'vtt');
        if (!in_array($format, ['font', 'ass', 'vtt'], true)) {
            throw new \InvalidArgumentException('Unsupported subtitle rendition.');
        }
        $sourceIdentity = $asset->sourceFingerprint ?? self::fingerprint($asset->source->filePath);
        if (!hash_equals($sourceIdentity, self::fingerprint($asset->source->filePath))) {
            throw new \RuntimeException('The authorized subtitle source changed.');
        }
        $sourceKey = hash('xxh128', $asset->source->videoId->toString() . $asset->source->hash . $sourceIdentity);
        $directory = $this->directory . '/' . $sourceKey;
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException('Unable to create subtitle cache.');
        }
        $identity = hash('xxh128', $asset->revision . $asset->key . $format);
        $path = $directory . '/' . $identity . '.' . $format;
        $lock = fopen($directory . '/prepare.lock', 'c');
        if ($lock === false) {
            throw new \RuntimeException('Unable to open subtitle cache lease.');
        }
        $budgetLock = null;
        $staleLease = null;
        $stagedInput = null;
        $dispatched = false;
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                return null;
            }
            if (is_file($path)) {
                @unlink($path . '.pending');
                touch($path);
                return $path;
            }
            $statePath = $path . '.pending';
            if (is_file($statePath) && filemtime($statePath) > time() - 150) {
                return is_file($path) ? $path : null;
            }
            if (is_file($statePath)) {
                $staleLease = fopen($path . '.lock', 'c');
                if ($staleLease === false || !flock($staleLease, LOCK_EX | LOCK_NB)) {
                    return null;
                }
            }
            @unlink($statePath);
            if (is_file($path . '.failed') && filemtime($path . '.failed') > time() - 300) {
                throw new \RuntimeException('Subtitle preparation failed; retry later.');
            }
            $budgetLock = fopen($this->directory . '/budget.lock', 'c');
            if ($budgetLock === false || !flock($budgetLock, LOCK_EX | LOCK_NB)) {
                return null;
            }
            @unlink($path . '.part');
            $this->evict();
            if ($this->reservedBytes($this->directory . '/*/*') + self::MAX_BYTES > 512 * 1024 * 1024
                || $this->reservedBytes($directory . '/*') + self::MAX_BYTES > self::MAX_BYTES * 4) {
                return null;
            }
            $source = $asset->source->filePath;
            $sidecar = $asset->sourceKind === 'sidecar';
            if ($sidecar) {
                if ($asset->libraryId === null || $asset->resolvedPath === null) {
                    throw new \RuntimeException('Subtitle placement is unavailable.');
                }
                $contents = $this->files->readSidecar($asset->libraryId, $asset->resolvedPath, self::MAX_BYTES);
                if ($contents === null) {
                    throw new \RuntimeException('Subtitle sidecar exceeds its limit or is unavailable.');
                }
                if ($asset->sidecarContentDigest !== null && !hash_equals($asset->sidecarContentDigest, hash('xxh3', $contents))) {
                    throw new \RuntimeException('The authorized subtitle sidecar changed.');
                }
                $contents = TextFileDecoder::utf8($contents, $asset->language);
                $source = $path . '.input-' . bin2hex(random_bytes(8));
                $stagedInput = $source;
                if (file_put_contents($source, $contents) !== strlen($contents)) {
                    throw new \RuntimeException('Unable to stage subtitle sidecar.');
                }
            }
            $bytes = 0;
            foreach (glob($directory . '/*') ?: [] as $entry) {
                $bytes += is_file($entry) ? (int) filesize($entry) : 0;
            }
            if ($bytes > self::MAX_BYTES * 4) {
                throw new \RuntimeException('Subtitle source cache budget exceeded.');
            }
            $leaseToken = bin2hex(random_bytes(16));
            $payload = json_encode([
                'type' => 'subtitle_asset',
                'leaseToken' => $leaseToken,
                'source' => $source,
                'sourceIdentity' => $sidecar ? self::fingerprint($source) : $sourceIdentity,
                'videoSource' => $asset->source->filePath,
                'videoSourceIdentity' => $sourceIdentity,
                'output' => $path,
                'format' => $format,
                'codec' => $asset->codec,
                'sidecar' => $sidecar,
                'streamIndex' => $asset->streamIndex,
                'origin' => $sidecar ? null : $asset->source->sourceTimestampOrigin,
            ], JSON_THROW_ON_ERROR);
            // Persist the lease before dispatch: another request must never queue the same producer.
            if (file_put_contents($statePath, $leaseToken) !== strlen($leaseToken)) {
                @unlink($statePath);
                throw new \RuntimeException('Unable to persist subtitle preparation lease.');
            }
            if (is_resource($staleLease)) {
                flock($staleLease, LOCK_UN);
                fclose($staleLease);
                $staleLease = null;
            }
            try {
                $this->bus->dispatch(new PrepareSubtitleAsset($payload), [new TransportNamesStamp(['async'])]);
                $dispatched = true;
            } catch (\Throwable $error) {
                @unlink($statePath);
                if ($sidecar) {
                    @unlink($source);
                }
                throw $error;
            }
            return null;
        } finally {
            if (!$dispatched && $stagedInput !== null) {
                @unlink($stagedInput);
            }
            if (is_resource($staleLease)) {
                flock($staleLease, LOCK_UN);
                fclose($staleLease);
            }
            if (is_resource($budgetLock)) {
                flock($budgetLock, LOCK_UN);
                fclose($budgetLock);
            }
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @phpstan-impure */
    public static function fingerprint(string $path): string
    {
        clearstatcache(true, $path);
        $stat = stat($path);
        if ($stat === false) {
            throw new \RuntimeException('Subtitle source is unavailable.');
        }
        return implode(':', [$stat['dev'], $stat['ino'], $stat['size'], $stat['mtime'], $stat['ctime']]);
    }

    private function reservedBytes(string $pattern): int
    {
        $bytes = 0;
        foreach (glob($pattern) ?: [] as $path) {
            if (!is_file($path) || str_ends_with($path, '.lock')) {
                continue;
            }
            $bytes += str_ends_with($path, '.pending') ? self::MAX_BYTES : (int) filesize($path);
        }
        return $bytes;
    }

    private function evict(): void
    {
        $entries = glob($this->directory . '/*/*') ?: [];
        foreach ($entries as $entry) {
            if (!str_ends_with($entry, '.pending') || filemtime($entry) > time() - 150) {
                continue;
            }
            $output = substr($entry, 0, -8);
            $lease = fopen($output . '.lock', 'c');
            if ($lease !== false) {
                if (flock($lease, LOCK_EX | LOCK_NB)) {
                    @unlink($entry);
                    @unlink($output . '.part');
                    foreach (glob($output . '.input-*') ?: [] as $input) {
                        @unlink($input);
                    }
                    flock($lease, LOCK_UN);
                }
                fclose($lease);
            }
        }
        $entries = glob($this->directory . '/*/*') ?: [];
        $bytes = 0;
        foreach ($entries as $path) {
            if (is_file($path)) {
                $bytes += (int) filesize($path);
            }
        }
        usort($entries, static fn(string $a, string $b): int => filemtime($a) <=> filemtime($b));
        foreach ($entries as $path) {
            if (str_ends_with($path, '.lock') || str_ends_with($path, '.pending') || filemtime($path) > time() - 300) {
                continue;
            }
            if ($bytes + self::MAX_BYTES <= 512 * 1024 * 1024 && filemtime($path) > time() - 86400) {
                continue;
            }
            $size = (int) filesize($path);
            if (@unlink($path)) {
                $bytes -= $size;
            }
        }
    }
}
