<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure\Feed;

use App\SpokenAudio\Application\DTO\FetchedFeed;
use App\SpokenAudio\Application\Exception\FeedRefusedException;
use App\SpokenAudio\Application\Exception\NoPodcastException;
use App\SpokenAudio\Application\Port\FeedReaderInterface;
use App\SpokenAudio\Application\Port\FeedSourceInterface;
use App\SpokenAudio\Application\Service\CoverPicture;
use App\SpokenAudio\Domain\Model\PodcastFeed;
use App\SpokenAudio\Domain\ValueObject\FeedAddress;
use App\SpokenAudio\Domain\ValueObject\FeedRefusal;
use Baander\HttpClient\DownloadedFile;
use Baander\HttpClient\DownloadEnd;
use Baander\HttpClient\DownloadFailedException;
use Baander\HttpClient\DownloadRefusal;
use Baander\HttpClient\FileVersion;
use Baander\HttpClient\PublicDownload;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use InvalidArgumentException;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(FeedSourceInterface::class)]
final readonly class FeedDownload implements FeedSourceInterface
{
    /** After decompression. */
    private const int FEED_BYTES = 33_554_432;

    /** A member waits for the feed, and for a worker nothing else goes on meanwhile. */
    private const float SECONDS = 15.0;
    private const float PICTURE_SECONDS = 8.0;

    public function __construct(
        private PublicDownload $download,
        private FeedReaderInterface $reader,
    ) {}

    #[\Override]
    public function find(FeedAddress $typed): FetchedFeed
    {
        return $this->at($typed) ?? throw new FeedRefusedException(FeedRefusal::NoPodcast);
    }

    #[\Override]
    public function readAgain(PodcastFeed $feed): ?FetchedFeed
    {
        $state = $feed->getState();
        $known = $state->etag === null && $state->modified === null ? null : new FileVersion($state->address->url, $state->etag, $state->modified);
        $path = self::temporary();
        $file = $this->fetch($state->address, $path, $known);
        if ($file->end === DownloadEnd::Unchanged) {
            unlink($path);

            return null;
        }
        $fetched = $this->read($state->address, $file, $path) ?? throw new FeedRefusedException(FeedRefusal::NoPodcast);
        $movedTo = FeedAddress::fromText($fetched->read->facts->movedTo ?? '');
        if (!$movedTo instanceof FeedAddress || in_array($movedTo->digest(), [$state->address->digest(), $fetched->address->digest()], true)) {
            return $fetched;
        }
        try {
            // The publisher asks for it, and a podcast has to answer there.
            return $this->at($movedTo, isPageRead: false, before: $fetched->addresses) ?? $fetched;
        } catch (FeedRefusedException) {
            return $fetched;
        }
    }

    #[\Override]
    public function picture(#[\SensitiveParameter] string $address): ?CoverPicture
    {
        $path = self::temporary();
        try {
            $file = $this->download->fetch($address, $path, CoverPicture::MAX_BYTES, self::PICTURE_SECONDS);

            return $file->end === DownloadEnd::Complete ? CoverPicture::fromFile($path) : null;
        } catch (DownloadFailedException) {
            return null;
        } finally {
            unlink($path);
        }
    }

    /** @param list<string> $before the addresses that led here */
    private function at(FeedAddress $address, bool $isPageRead = true, #[\SensitiveParameter] array $before = []): ?FetchedFeed
    {
        $path = self::temporary();
        $file = $this->fetch($address, $path);
        $feed = $this->read($address, $file, $path, $before);
        if ($feed !== null || !$isPageRead) {
            if ($feed === null) {
                unlink($path);
            }

            return $feed;
        }
        $link = $this->reader->linkIn($path);
        unlink($path);
        try {
            $next = $link === null ? null : FeedAddress::fromText((string) UriResolver::resolve(new Uri($file->version->url), new Uri($link)));
        } catch (InvalidArgumentException) {
            return null;
        }

        return match (true) {
            $next instanceof FeedAddress => $this->at($next, isPageRead: false, before: [...$before, $address->url]),
            $next instanceof FeedRefusal => throw new FeedRefusedException($next),
            default => null,
        };
    }

    private function fetch(FeedAddress $address, string $path, ?FileVersion $known = null): DownloadedFile
    {
        try {
            $file = $this->download->fetch($address->url, $path, self::FEED_BYTES, self::SECONDS, $known);
        } catch (DownloadFailedException $failure) {
            unlink($path);
            throw new FeedRefusedException(match ($failure->reason) {
                DownloadRefusal::NotPublic => FeedRefusal::NotPublic,
                DownloadRefusal::TooLarge => FeedRefusal::TooLarge,
                DownloadRefusal::Status => match ($failure->status) {
                    401, 402, 403 => FeedRefusal::Refused,
                    404 => FeedRefusal::NotFound,
                    410 => FeedRefusal::Gone,
                    default => FeedRefusal::NoAnswer,
                },
                DownloadRefusal::NoAnswer, DownloadRefusal::TooManyRedirects => FeedRefusal::NoAnswer,
            });
        }
        if ($file->end === DownloadEnd::Paused) {
            unlink($path);
            throw new FeedRefusedException(FeedRefusal::NoAnswer);
        }

        return $file;
    }

    /**
     * @param list<string> $before
     *
     * @return ?FetchedFeed null for a file that is no feed, which stays
     */
    private function read(FeedAddress $asked, DownloadedFile $file, string $path, #[\SensitiveParameter] array $before = []): ?FetchedFeed
    {
        try {
            $read = $this->reader->read($path);
        } catch (NoPodcastException) {
            return null;
        }
        $moved = $file->moved === null ? null : FeedAddress::fromText($file->moved);

        return new FetchedFeed(
            $read,
            $moved instanceof FeedAddress ? $moved : $asked,
            [...$before, $asked->url, $file->version->url, ...($file->moved === null ? [] : [$file->moved])],
            $file->version->etag,
            $file->version->modified,
            static function () use ($path): void {
                if (is_file($path)) {
                    unlink($path);
                }
            },
        );
    }

    private static function temporary(): string
    {
        return tempnam(sys_get_temp_dir(), 'podcast-') ?: throw new \RuntimeException('No temporary file could be made.');
    }
}
