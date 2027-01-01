<?php

declare(strict_types=1);

namespace Baander\HttpClient;

use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Fetches files from addresses that a member or a feed names. Redirects lead to any public host, since the files of
 * podcasts pass several counting services, and each hop is resolved, checked and pinned by itself.
 */
final readonly class PublicDownload
{
    private const int MOST_REDIRECTS = 10;

    /** How long a host may send nothing. */
    private const float IDLE_SECONDS = 15.0;

    /** What a host can say to tell its versions apart. */
    private const int VALIDATOR_BYTES = 500;

    private const string USER_AGENT = 'Baander/1.0 (https://baander.app; contact@baander.app)';

    /** @var \Closure(): float seconds of a clock that only goes on */
    private \Closure $now;

    /** @param ?\Closure(): float $now */
    public function __construct(
        private HttpClientInterface $httpClient,
        private PublicDestinationPolicy $destinations,
        ?\Closure $now = null,
    ) {
        $this->now = $now ?? static fn (): float => hrtime(true) / 1e9;
    }

    /**
     * Fetches a file from its beginning. A compressed answer is written as what it holds, whose size counts.
     *
     * @param string       $target what it holds is replaced, unless the answer is that the file is unchanged
     * @param ?FileVersion $known  a version that does not have to come again
     * @param ?\Closure(int, ?int): void $onProgress gets the bytes that came, and the size that the host states, about once a second
     *
     * @throws DownloadFailedException
     */
    public function fetch(#[\SensitiveParameter] string $url, string $target, int $maxBytes, float $seconds, ?FileVersion $known = null, ?\Closure $onProgress = null): DownloadedFile
    {
        $deadline = ($this->now)() + $seconds;
        $headers = array_filter(['if-none-match' => $known?->etag, 'if-modified-since' => $known?->etag === null ? $known?->modified : null]);
        [$response, $version, $moved, $passed] = $this->open($url, $headers, $deadline);
        if ($known !== null && $response->getStatusCode() === 304) {
            $response->cancel();

            return new DownloadedFile(DownloadEnd::Unchanged, new FileVersion($version->url, $known->etag, $known->modified), 0, moved: $moved, passed: $passed);
        }

        return $this->write($response, $version, $moved, $passed, $target, 0, $maxBytes, $deadline, $onProgress);
    }

    /**
     * Goes on with a file of which the target holds the beginning, at the address that answered then. A host that sends all
     * of it again replaces that.
     *
     * @param ?\Closure(int, ?int): void $onProgress as for a file from its beginning
     *
     * @return ?DownloadedFile null when the rest of this version is not to be had any more, so that the file has to be fetched anew
     *
     * @throws DownloadFailedException
     */
    public function resume(FileVersion $version, string $target, int $maxBytes, float $seconds, ?\Closure $onProgress = null): ?DownloadedFile
    {
        $deadline = ($this->now)() + $seconds;
        clearstatcache(true, $target);
        $held = is_file($target) ? (int) filesize($target) : 0;
        $exactly = $version->exactly();
        if ($held === 0 || $exactly === null) {
            return null;
        }
        try {
            // Parts of a compressed answer do not fit together.
            [$response, $answered, $moved, $passed] = $this->open($version->url, ['range' => "bytes={$held}-", 'if-range' => $exactly, 'accept-encoding' => 'identity'], $deadline, [416]);
        } catch (DownloadFailedException $failure) {
            // Many of these addresses are good for some hours only.
            return $failure->reason === DownloadRefusal::Status ? null : throw $failure;
        }
        $status = $response->getStatusCode();
        if ($status === 200) {
            return $this->write($response, $answered, $moved, $passed, $target, 0, $maxBytes, $deadline, $onProgress);
        }
        $range = $response->getHeaders(false)['content-range'][0] ?? '';
        if ($status === 206 && preg_match('~^bytes (\d+)-\d+/(\d+|\*)$~D', $range, $parts) === 1 && (int) $parts[1] === $held) {
            return $this->write($response, $version, null, $passed, $target, $held, $maxBytes, $deadline, $onProgress);
        }
        $response->cancel();

        return $status === 416 && $range === "bytes */{$held}" ? new DownloadedFile(DownloadEnd::Complete, $version, $held, $held, resumedAt: $held) : null;
    }

    /**
     * Follows an address until a host answers with something else than a redirect.
     *
     * @param array<string, string> $headers
     * @param list<int>             $accepted statuses beside success and 304 that are no failure
     *
     * @return array{ResponseInterface, FileVersion, ?string, list<string>} with the address that took the place of the asked one for good, and those on the way
     */
    private function open(#[\SensitiveParameter] string $url, array $headers, float $deadline, array $accepted = []): array
    {
        $url = self::secured($url);
        $moved = null;
        $passed = [];
        $isForGood = true;
        for ($hop = 0; ; ++$hop) {
            $response = $this->request($url, $headers, $deadline);
            try {
                $status = $response->getStatusCode();
                $answer = $response->getHeaders(false);
            } catch (ExceptionInterface) {
                $response->cancel();
                throw new DownloadFailedException(DownloadRefusal::NoAnswer);
            }
            if (!in_array($status, [301, 302, 303, 307, 308], true)) {
                if (($status < 200 || $status >= 300) && $status !== 304 && !in_array($status, $accepted, true)) {
                    $response->cancel();
                    throw new DownloadFailedException(DownloadRefusal::Status, $status);
                }

                return [$response, new FileVersion($url, self::validator($answer['etag'][0] ?? null), self::validator($answer['last-modified'][0] ?? null)), $moved, $passed];
            }
            $response->cancel();
            $next = $answer['location'][0] ?? '';
            if ($next === '') {
                throw new DownloadFailedException(DownloadRefusal::Status, $status);
            }
            if ($hop === self::MOST_REDIRECTS) {
                throw new DownloadFailedException(DownloadRefusal::TooManyRedirects);
            }
            try {
                $next = (string) UriResolver::resolve(new Uri($url), new Uri($next));
            } catch (\InvalidArgumentException) {
                throw new DownloadFailedException(DownloadRefusal::NotPublic);
            }
            $url = self::secured($next);
            $isForGood = $isForGood && in_array($status, [301, 308], true);
            $moved = $isForGood ? $url : $moved;
            $passed[] = $url;
        }
    }

    /** @param array<string, string> $headers */
    private function request(#[\SensitiveParameter] string $url, array $headers, float $deadline): ResponseInterface
    {
        $remaining = $deadline - ($this->now)();
        if ($remaining <= 0) {
            throw new DownloadFailedException(DownloadRefusal::NoAnswer);
        }
        try {
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));
            $destination = $this->destinations->resolve($url, [$host], [], hrtime(true) / 1e9 + $remaining);
        } catch (UnsafeDestinationException) {
            throw new DownloadFailedException(DownloadRefusal::NotPublic);
        }

        return $this->httpClient->request('GET', $url, [
            'headers' => $headers + ['accept' => '*/*', 'user-agent' => self::USER_AGENT],
            'timeout' => min(self::IDLE_SECONDS, $remaining),
            // The loop that reads ends at the deadline. This holds where no loop runs.
            'max_duration' => $remaining + self::IDLE_SECONDS,
            'buffer' => false,
            'resolve' => [$destination['host'] => $destination['ips'][0]],
            'proxy' => '',
            'no_proxy' => '*',
            'verify_peer' => true,
            'verify_host' => true,
            'max_redirects' => 0,
            'http_version' => '1.1',
            'extra' => ['curl' => [CURLOPT_FRESH_CONNECT => true, CURLOPT_FORBID_REUSE => true]],
        ]);
    }

    /**
     * @param list<string>               $passed
     * @param int                        $held       the bytes of the target that stay
     * @param ?\Closure(int, ?int): void $onProgress
     */
    private function write(ResponseInterface $response, FileVersion $version, ?string $moved, array $passed, string $target, int $held, int $maxBytes, float $deadline, ?\Closure $onProgress): DownloadedFile
    {
        $headers = $response->getHeaders(false);
        $length = ctype_digit($headers['content-length'][0] ?? '') && !isset($headers['content-encoding']) ? (int) $headers['content-length'][0] : null;
        $total = $length === null ? null : $held + $length;
        $file = $total > $maxBytes ? null : fopen($target, $held === 0 ? 'wb' : 'ab');
        if ($file === null) {
            $response->cancel();
            throw new DownloadFailedException(DownloadRefusal::TooLarge, total: $total);
        }
        if ($file === false) {
            $response->cancel();
            throw new \RuntimeException('The file of a download cannot be written.');
        }
        try {
            $bytes = $held;
            $told = $onProgress === null ? 0.0 : ($this->now)();
            $isComplete = $this->read($response, $deadline, function (string $part) use ($file, $maxBytes, $total, $onProgress, &$bytes, &$told): void {
                if ($bytes + strlen($part) > $maxBytes) {
                    throw new DownloadFailedException(DownloadRefusal::TooLarge, total: $total);
                }
                if (fwrite($file, $part) !== strlen($part)) {
                    throw new \RuntimeException('The file of a download cannot be written.');
                }
                $bytes += strlen($part);
                if ($onProgress !== null && ($this->now)() - $told >= 1) {
                    $told = ($this->now)();
                    $onProgress($bytes, $total);
                }
            });
        } catch (ExceptionInterface) {
            // What came before the connection broke stays of use.
            $isComplete = $bytes > $held ? false : throw new DownloadFailedException(DownloadRefusal::NoAnswer);
        } finally {
            $response->cancel();
            fclose($file);
        }

        $end = $isComplete || $bytes === $total ? DownloadEnd::Complete : DownloadEnd::Paused;

        return new DownloadedFile($end, $version, $bytes, $total, $headers['content-type'][0] ?? null, $moved, $held, $passed);
    }

    /**
     * @param \Closure(string): void $take
     *
     * @return bool false when the time was used up before the end
     */
    private function read(ResponseInterface $response, float $deadline, \Closure $take): bool
    {
        $last = ($this->now)();
        // A stream ends after each wait in vain, and another one goes on where it was.
        while (true) {
            foreach ($this->httpClient->stream($response, 1.0) as $chunk) {
                $now = ($this->now)();
                if (!$chunk->isTimeout()) {
                    $last = $now;
                    $take($chunk->getContent());
                    if ($chunk->isLast()) {
                        return true;
                    }
                }
                if ($now >= $deadline) {
                    return false;
                }
                if ($now - $last > self::IDLE_SECONDS) {
                    throw new DownloadFailedException(DownloadRefusal::NoAnswer);
                }
            }
        }
    }

    /** The address over HTTPS, without the part that no server gets, and with spaces and letters beyond ASCII encoded. */
    private static function secured(#[\SensitiveParameter] string $url): string
    {
        try {
            $url = (string) new Uri(trim($url));
        } catch (\InvalidArgumentException) {
            throw new DownloadFailedException(DownloadRefusal::NotPublic);
        }

        return (string) preg_replace(['~#.*$~sD', '~^http://([^/?:]+)(?::80)?(?=[/?]|$)~iD'], ['', 'https://$1'], $url);
    }

    /** Null for one that is no line of printable ASCII, which is neither stored nor sent back. */
    private static function validator(?string $value): ?string
    {
        return $value !== null && strlen($value) <= self::VALIDATOR_BYTES && preg_match('/^[\x20-\x7E]+$/D', $value) === 1 ? $value : null;
    }
}
