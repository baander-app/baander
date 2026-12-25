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

    /** What the cached assets of one source may hold: a film with styled subtitles can carry dozens of fonts. */
    private const int SOURCE_BYTES = 256 * 1024 * 1024;

    private const int TOTAL_BYTES = 512 * 1024 * 1024;

    /** How many preparations of one source may wait or run at a time, each of one or more assets. */
    private const int MOST_PENDING = 4;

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
        $format ??= $asset->sourceKind === 'font' ? 'font' : self::textFormat($asset->codec);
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
        $path = self::path($directory, $asset->revision, $asset->key, $format);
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
            $free = self::TOTAL_BYTES - $this->reservedBytes($this->directory . '/*/*') - self::MAX_BYTES;
            if (self::pendingPasses($directory) >= self::MOST_PENDING || $free < 0) {
                return null;
            }
            $freeForSource = self::SOURCE_BYTES - $this->reservedBytes($directory . '/*') - self::MAX_BYTES;
            if ($freeForSource < 0) {
                throw new \RuntimeException('Subtitle source cache budget exceeded.');
            }
            $alongside = array_slice(self::missingAlongside($asset, $directory), 0, intdiv(min($free, $freeForSource), self::MAX_BYTES));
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
                'start' => $sidecar ? null : $asset->source->sourceTimestampOrigin ?? $asset->source->containerStartTime,
                'alongside' => $alongside,
            ], JSON_THROW_ON_ERROR);
            // Persist the leases before dispatch: another request must never queue the same producer.
            $leases = [$statePath, ...array_map(static fn (array $output): string => $output['path'] . '.pending', $alongside)];
            foreach ($leases as $lease) {
                if (file_put_contents($lease, $leaseToken) !== strlen($leaseToken)) {
                    self::release($leases);
                    throw new \RuntimeException('Unable to persist subtitle preparation lease.');
                }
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
                self::release($leases);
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

    private static function textFormat(string $codec): string
    {
        return in_array($codec, ['ass', 'ssa'], true) ? 'ass' : 'vtt';
    }

    private static function path(string $directory, string $revision, string $key, string $format): string
    {
        return $directory . '/' . hash('xxh128', $revision . $key . $format) . '.' . $format;
    }

    /**
     * The source's other text streams that nobody has prepared or is preparing. The cues of a
     * Matroska stream lie all along the file, so the reading that writes one stream can write them all.
     *
     * @return list<array{streamIndex: int, format: string, path: string}>
     */
    private static function missingAlongside(VideoSubtitleAsset $asset, string $directory): array
    {
        $missing = [];
        foreach ($asset->textStreams as $key => $stream) {
            $format = self::textFormat($stream['codec']);
            $path = self::path($directory, $asset->revision, $key, $format);
            if ($key !== $asset->key && !is_file($path) && !is_file($path . '.pending') && !is_file($path . '.failed')) {
                $missing[] = ['streamIndex' => $stream['streamIndex'], 'format' => $format, 'path' => $path];
            }
        }

        return $missing;
    }

    /** How many preparations of the source wait or run: the leases of one share its token. */
    private static function pendingPasses(string $directory): int
    {
        return (glob($directory . '/*.pending') ?: [])
            |> (static fn (array $leases): array => array_map(static fn (string $lease): string => (string) @file_get_contents($lease), $leases))
            |> array_unique(...)
            |> count(...);
    }

    /** @param list<string> $leases */
    private static function release(array $leases): void
    {
        foreach ($leases as $lease) {
            @unlink($lease);
        }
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
            // A partial file grows only when a cue is read, which can be long after the one before it.
            $idle = str_contains($path, '.part-') ? SubtitleAssetWorker::LONGEST_SECONDS : 300;
            if (str_ends_with($path, '.lock') || str_ends_with($path, '.pending') || filemtime($path) > time() - $idle) {
                continue;
            }
            if ($bytes + self::MAX_BYTES <= self::TOTAL_BYTES && filemtime($path) > time() - 86400) {
                continue;
            }
            $size = (int) filesize($path);
            if (@unlink($path)) {
                $bytes -= $size;
            }
        }
    }
}
