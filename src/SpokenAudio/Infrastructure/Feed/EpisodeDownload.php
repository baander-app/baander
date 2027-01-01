<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure\Feed;

use App\SpokenAudio\Application\DTO\EpisodeToFetch;
use App\SpokenAudio\Application\DTO\FetchedPart;
use App\SpokenAudio\Application\Exception\FileRefusedException;
use App\SpokenAudio\Application\Port\EpisodeSourceInterface;
use App\SpokenAudio\Domain\ValueObject\FileFailure;
use Baander\HttpClient\DownloadedFile;
use Baander\HttpClient\DownloadEnd;
use Baander\HttpClient\DownloadFailedException;
use Baander\HttpClient\DownloadRefusal;
use Baander\HttpClient\FileVersion;
use Baander\HttpClient\PublicDownload;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(EpisodeSourceInterface::class)]
final readonly class EpisodeDownload implements EpisodeSourceInterface
{
    public function __construct(private PublicDownload $download) {}

    #[\Override]
    public function fetch(EpisodeToFetch $turn, string $path, int $maxBytes, float $seconds, \Closure $onProgress): FetchedPart
    {
        $part = $turn->part;
        $held = $part === null || !is_file($path) ? 0 : (int) filesize($path);
        $progress = static function (int $bytes, ?int $total) use ($onProgress): void {
            $onProgress($bytes);
        };
        try {
            $file = $part === null || $held === 0
                ? null
                : $this->download->resume(new FileVersion($part['url'], $part['etag'], $part['modified']), $path, $maxBytes, $seconds, $progress);
            $file ??= $this->download->fetch($turn->address, $path, $maxBytes, $seconds, onProgress: $progress);
        } catch (DownloadFailedException $failure) {
            throw new FileRefusedException(match ($failure->reason) {
                DownloadRefusal::NotPublic => FileFailure::NotPublic,
                DownloadRefusal::TooLarge => FileFailure::TooLarge,
                DownloadRefusal::Status => match (true) {
                    in_array($failure->status, [404, 410], true) => FileFailure::NotFound,
                    $failure->status >= 400 && $failure->status < 500 && $failure->status !== 429 => FileFailure::Refused,
                    default => FileFailure::NoAnswer,
                },
                DownloadRefusal::NoAnswer, DownloadRefusal::TooManyRedirects => FileFailure::NoAnswer,
            }, $failure->total);
        }

        return new FetchedPart(
            $file->end === DownloadEnd::Complete,
            $file->bytes,
            self::part($file),
            beganAnew: $held > 0 && $file->resumedAt === 0,
        );
    }

    /** @return array{url: string, etag: ?string, modified: ?string, total: ?int} */
    private static function part(DownloadedFile $file): array
    {
        return ['url' => $file->version->url, 'etag' => $file->version->etag, 'modified' => $file->version->modified, 'total' => $file->total];
    }
}
