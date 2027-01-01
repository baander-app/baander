<?php

declare(strict_types=1);

namespace Baander\HttpClient\Tests;

use Baander\HttpClient\DownloadedFile;
use Baander\HttpClient\DownloadEnd;
use Baander\HttpClient\DownloadFailedException;
use Baander\HttpClient\DownloadRefusal;
use Baander\HttpClient\FileVersion;
use Baander\HttpClient\PublicDestinationPolicy;
use Baander\HttpClient\PublicDownload;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\DecoratorTrait;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\Response\ResponseStream;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

final class PublicDownloadTest extends TestCase
{
    private const string FEED = 'https://media.baander.app/havnesnak.xml?key=hemmelig';

    private string $target;
    /** @var list<array{string, array<string, mixed>}> */
    private array $calls = [];
    private float $time = 0.0;
    /** How far the clock goes at each look. */
    private float $pace = 0.0;

    protected function setUp(): void
    {
        $this->target = tempnam(sys_get_temp_dir(), 'download-') ?: throw new \RuntimeException('No temporary file.');
    }

    protected function tearDown(): void
    {
        unlink($this->target);
    }

    public function testAFileArrivesThroughSeveralHosts(): void
    {
        $file = $this->download([
            self::redirect(302, 'https://count.baander.app/a'),
            self::redirect(302, '/b'),
            self::redirect(307, 'https://cdn.baander.app/episode.mp3?ticket=7'),
            new MockResponse(['first ', 'second'], ['response_headers' => ['etag: "v1"', 'last-modified: Fri, 01 Jan 2027 05:00:00 GMT', 'content-type: audio/mpeg', 'content-length: 12']]),
        ])->fetch(self::FEED, $this->target, 100, 10);

        self::assertSame('first second', file_get_contents($this->target));
        self::assertEquals(
            new DownloadedFile(
                DownloadEnd::Complete,
                new FileVersion('https://cdn.baander.app/episode.mp3?ticket=7', '"v1"', 'Fri, 01 Jan 2027 05:00:00 GMT'),
                bytes: 12,
                total: 12,
                type: 'audio/mpeg',
                passed: ['https://count.baander.app/a', 'https://count.baander.app/b', 'https://cdn.baander.app/episode.mp3?ticket=7'],
            ),
            $file,
        );
        self::assertSame(
            [self::FEED, 'https://count.baander.app/a', 'https://count.baander.app/b', 'https://cdn.baander.app/episode.mp3?ticket=7'],
            array_column($this->calls, 0),
        );
        foreach ($this->calls as [$url, $options]) {
            self::assertSame([parse_url($url, PHP_URL_HOST) => '1.1.1.1'], $options['resolve']);
            self::assertSame([0, '', '*', true, true], [$options['max_redirects'], $options['proxy'], $options['no_proxy'], $options['verify_peer'], $options['verify_host']]);
            self::assertEqualsCanonicalizing(['accept', 'user-agent', 'accept-encoding'], array_keys(array_filter($options['normalized_headers'])) + [2 => 'accept-encoding']);
        }
    }

    /** @param list<string> $addresses */
    #[TestWith([['127.0.0.1']])]
    #[TestWith([['10.0.0.1']])]
    #[TestWith([['192.168.1.10']])]
    #[TestWith([['169.254.169.254']])]
    #[TestWith([['::1']])]
    #[TestWith([['::ffff:10.0.0.1']])]
    #[TestWith([['1.1.1.1', '10.0.0.1']])]
    #[TestWith([[]])]
    public function testNothingIsSentToAHostInsideAlsoBehindAPublicOne(array $addresses): void
    {
        foreach ([self::FEED, 'https://inside.baander.app/feed'] as $address) {
            $this->calls = [];
            $download = $this->download([self::redirect(302, 'https://inside.baander.app/admin')], static fn (string $host): array => $host === 'inside.baander.app' ? $addresses : ['1.1.1.1']);

            self::assertSame([DownloadRefusal::NotPublic, null], $this->refusal(fn () => $download->fetch($address, $this->target, 100, 10)));
            self::assertSame($address === self::FEED ? [self::FEED] : [], array_column($this->calls, 0));
        }
    }

    #[TestWith(['ftp://media.baander.app/a'])]
    #[TestWith(['https://media.baander.app:8443/a'])]
    #[TestWith(['http://media.baander.app:8080/a'])]
    #[TestWith(['https://ghita:hemmelig@media.baander.app/a'])]
    #[TestWith(['https://1.1.1.1/a'])]
    #[TestWith(['https:///a'])]
    #[TestWith(['file:///etc/passwd'])]
    public function testAnAddressOfAnotherKindIsRefusedAtOnceAndAsTheTargetOfARedirect(string $address): void
    {
        self::assertSame(DownloadRefusal::NotPublic, $this->refusal(fn () => $this->download([])->fetch($address, $this->target, 100, 10))[0]);
        self::assertSame(DownloadRefusal::NotPublic, $this->refusal(fn () => $this->download([self::redirect(302, $address)])->fetch(self::FEED, $this->target, 100, 10))[0]);
        self::assertCount(1, $this->calls);
    }

    public function testAnAddressWithoutEncryptionIsAskedWithIt(): void
    {
        $this->download([self::redirect(301, 'http://cdn.baander.app:80/a?b=c'), new MockResponse('x')])->fetch('http://media.baander.app/feed#top', $this->target, 100, 10);

        self::assertSame(['https://media.baander.app/feed', 'https://cdn.baander.app/a?b=c'], array_column($this->calls, 0));
    }

    public function testRedirectsEndAfterTheTenth(): void
    {
        $download = $this->download(array_fill(0, 20, self::redirect(302, '/again')));

        self::assertSame([DownloadRefusal::TooManyRedirects, null], $this->refusal(fn () => $download->fetch(self::FEED, $this->target, 100, 10)));
        self::assertCount(11, $this->calls);
    }

    public function testARedirectToNowhereIsAFailure(): void
    {
        self::assertSame([DownloadRefusal::Status, 302], $this->refusal(fn () => $this->download([new MockResponse('', ['http_code' => 302])])->fetch(self::FEED, $this->target, 100, 10)));
    }

    public function testOnlyAnUnbrokenRowOfPermanentRedirectsMovesAnAddress(): void
    {
        $moved = fn (MockResponse ...$redirects): ?string => $this->download([...array_values($redirects), new MockResponse('x')])->fetch(self::FEED, $this->target, 100, 10)->moved;

        self::assertSame('https://new.baander.app/feed', $moved(self::redirect(301, 'https://new.baander.app/feed')));
        self::assertSame('https://b.baander.app/feed', $moved(self::redirect(308, 'https://a.baander.app/feed'), self::redirect(301, 'https://b.baander.app/feed')));
        self::assertSame('https://a.baander.app/feed', $moved(self::redirect(301, 'https://a.baander.app/feed'), self::redirect(302, 'https://cdn.baander.app/feed')));
        self::assertNull($moved(self::redirect(302, 'https://a.baander.app/feed'), self::redirect(301, 'https://b.baander.app/feed')));
    }

    /** @param array<string, mixed> $info */
    #[DataProvider('sizes')]
    public function testNoMoreThanTheLimitIsWritten(array $info): void
    {
        $download = $this->download([new MockResponse(['12345', '67890', 'x'], $info)]);

        self::assertSame([DownloadRefusal::TooLarge, null], $this->refusal(fn () => $download->fetch(self::FEED, $this->target, 10, 10)));
        self::assertLessThanOrEqual(10, filesize($this->target));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function sizes(): iterable
    {
        yield 'stated' => [['response_headers' => ['content-length: 11']]];
        yield 'not stated' => [[]];
    }

    public function testAVersionThatIsKnownDoesNotComeAgain(): void
    {
        file_put_contents($this->target, 'as before');
        $known = new FileVersion('https://cdn.baander.app/feed', 'W/"7"', 'Fri, 01 Jan 2027 05:00:00 GMT');

        $file = $this->download([new MockResponse('', ['http_code' => 304])])->fetch(self::FEED, $this->target, 100, 10, $known);

        self::assertSame([DownloadEnd::Unchanged, 'W/"7"'], [$file->end, $file->version->etag]);
        self::assertSame('as before', file_get_contents($this->target));
        self::assertSame(['if-none-match: W/"7"'], $this->calls[0][1]['normalized_headers']['if-none-match']);
        self::assertArrayNotHasKey('if-modified-since', $this->calls[0][1]['normalized_headers']);
    }

    public function testADownloadEndsWhenItsTimeIsUsedUpAndGoesOnWhereItEnded(): void
    {
        $this->pace = 1.0;
        // It is looked at for the deadline, the request, the headers, and then for each part.
        $file = $this->download([new MockResponse(['12345', '67890', 'never'], ['response_headers' => ['etag: "v1"', 'content-length: 15']])])
            ->fetch(self::FEED, $this->target, 100, 4);
        self::assertSame([DownloadEnd::Paused, 10, 15], [$file->end, $file->bytes, $file->total]);

        $this->calls = [];
        $this->pace = 0.0;
        $rest = $this->download([new MockResponse('never', ['http_code' => 206, 'response_headers' => ['content-range: bytes 10-14/15', 'content-length: 5']])])
            ->resume($file->version, $this->target, 100, 5);
        self::assertSame([DownloadEnd::Complete, 15, 15], [$rest?->end, $rest?->bytes, $rest?->total]);
        self::assertSame('1234567890never', file_get_contents($this->target));
        self::assertSame(
            [['range: bytes=10-'], ['if-range: "v1"'], ['accept-encoding: identity']],
            array_map(fn (string $name): array => $this->calls[0][1]['normalized_headers'][$name], ['range', 'if-range', 'accept-encoding']),
        );
    }

    public function testWhatCameBeforeAConnectionBrokeStays(): void
    {
        $client = new class (new MockHttpClient([new MockResponse(['1234', '5678'], ['response_headers' => ['content-length: 8', 'etag: "v1"']])])) implements HttpClientInterface {
            use DecoratorTrait;

            public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
            {
                return new ResponseStream((function () use ($responses, $timeout): \Generator {
                    foreach ($this->client->stream($responses, $timeout) as $response => $chunk) {
                        yield $response => $chunk;
                        if ($chunk->getContent() !== '') {
                            throw new TransportException('The connection broke.');
                        }
                    }
                })());
            }
        };
        $file = new PublicDownload($client, new PublicDestinationPolicy(static fn (): array => ['1.1.1.1']))->fetch(self::FEED, $this->target, 100, 60);

        self::assertSame([DownloadEnd::Paused, 4, 8, '"v1"'], [$file->end, $file->bytes, $file->total, $file->version->etag]);
        self::assertSame('1234', file_get_contents($this->target));
    }

    #[TestWith(["\"\xFF\""])]
    #[TestWith(["\"a\tb\""])]
    public function testAValidatorThatIsNoPlainTextIsNone(string $etag): void
    {
        $file = $this->download([new MockResponse('x', ['response_headers' => ["etag: {$etag}", 'last-modified: ' . str_repeat('x', 501)]])])->fetch(self::FEED, $this->target, 100, 60);

        self::assertSame([null, null], [$file->version->etag, $file->version->modified]);
    }

    public function testSpacesAndLettersBeyondAsciiAreEncoded(): void
    {
        $this->download([self::redirect(302, '/Bjørn og Åse.mp3'), new MockResponse('x')])->fetch('https://media.baander.app/Søhest 1.mp3?a=ø&b=%20', $this->target, 100, 60);

        self::assertSame(['https://media.baander.app/S%C3%B8hest%201.mp3?a=%C3%B8&b=%20', 'https://media.baander.app/Bj%C3%B8rn%20og%20%C3%85se.mp3'], array_column($this->calls, 0));
    }

    public function testWhoeverWaitsHearsHowFarItIs(): void
    {
        $this->pace = 0.6;
        $told = [];
        $this->download([new MockResponse(['12', '34', '56', '78'], ['response_headers' => ['content-length: 8']])])
            ->fetch(self::FEED, $this->target, 100, 60, onProgress: static function (int $bytes, ?int $total) use (&$told): void { $told[] = [$bytes, $total]; });

        self::assertNotSame([], $told);
        $totals = array_column($told, 1);
        self::assertSame([8], array_unique($totals));
        $bytes = array_column($told, 0);
        sort($bytes);
        self::assertSame($bytes, array_column($told, 0));
    }

    public function testAFileOfWhichAllCameInTheLastMomentIsComplete(): void
    {
        $this->pace = 1.0;
        $file = $this->download([new MockResponse(['12345', '67890'], ['response_headers' => ['content-length: 10']])])->fetch(self::FEED, $this->target, 100, 4);

        self::assertSame([DownloadEnd::Complete, 10], [$file->end, $file->bytes]);
    }

    public function testAHostThatSendsAllOfItAgainReplacesThePart(): void
    {
        file_put_contents($this->target, 'old pa');

        $file = $this->download([new MockResponse('new file', ['response_headers' => ['etag: "v2"']])])->resume(new FileVersion(self::FEED, '"v1"'), $this->target, 100, 5);

        self::assertSame([DownloadEnd::Complete, '"v2"', 8], [$file?->end, $file?->version->etag, $file?->bytes]);
        self::assertSame('new file', file_get_contents($this->target));
    }

    /** @param list<string> $headers */
    #[TestWith([206, ['content-range: bytes 0-5/12']])]
    #[TestWith([206, []])]
    #[TestWith([403, []])]
    #[TestWith([404, []])]
    #[TestWith([416, ['content-range: bytes */3']])]
    public function testAPartWhoseRestIsNotToBeHadIsLeftAlone(int $status, array $headers): void
    {
        file_put_contents($this->target, 'old pa');

        self::assertNull($this->download([new MockResponse('other', ['http_code' => $status, 'response_headers' => $headers])])->resume(new FileVersion(self::FEED, '"v1"'), $this->target, 100, 5));
        self::assertSame('old pa', file_get_contents($this->target));
    }

    public function testAPartThatIsAllOfItIsComplete(): void
    {
        file_put_contents($this->target, 'all of it');

        $file = $this->download([new MockResponse('', ['http_code' => 416, 'response_headers' => ['content-range: bytes */9']])])->resume(new FileVersion(self::FEED, '"v1"'), $this->target, 100, 5);

        self::assertSame([DownloadEnd::Complete, 9], [$file?->end, $file?->bytes]);
    }

    #[TestWith([null, null, 'part'])]
    #[TestWith(['W/"1"', null, 'part'])]
    #[TestWith(['"1"', null, ''])]
    public function testWithoutAWayToTellItsVersionNothingIsAsked(?string $etag, ?string $modified, string $held): void
    {
        file_put_contents($this->target, $held);

        self::assertNull($this->download([])->resume(new FileVersion(self::FEED, $etag, $modified), $this->target, 100, 5));
    }

    public function testAHostThatFallsSilentIsGivenUp(): void
    {
        $this->pace = 3.0;
        // Each empty part is a wait in vain.
        $download = $this->download([new MockResponse(['12345', '', '', '', '', '', '', '', ''])]);

        self::assertSame([DownloadRefusal::NoAnswer, null], $this->refusal(fn () => $download->fetch(self::FEED, $this->target, 100, 60)));
    }

    public function testNoFailureNamesTheAddress(): void
    {
        foreach ([new MockResponse('', ['http_code' => 500]), new MockResponse('', ['error' => 'Could not connect to media.baander.app?key=hemmelig'])] as $answer) {
            try {
                $this->download([$answer])->fetch(self::FEED, $this->target, 100, 10);
                self::fail('The failure was not told.');
            } catch (DownloadFailedException $failure) {
                self::assertStringNotContainsString('baander.app', (string) $failure);
                self::assertStringNotContainsString('hemmelig', (string) $failure);
                self::assertNull($failure->getPrevious());
            }
        }
    }

    /**
     * @param list<MockResponse>                 $responses
     * @param ?\Closure(string): list<string>    $addresses
     */
    private function download(array $responses, ?\Closure $addresses = null): PublicDownload
    {
        $addresses ??= static fn (): array => ['1.1.1.1'];
        $transport = new MockHttpClient(function (string $method, string $url, array $options) use (&$responses): MockResponse {
            self::assertSame('GET', $method);
            $this->calls[] = [$url, $options];

            return array_shift($responses) ?? throw new \LogicException('No answer is left.');
        });

        return new PublicDownload($transport, new PublicDestinationPolicy($addresses), fn (): float => $this->time += $this->pace);
    }

    /**
     * @param \Closure(): mixed $fetch
     *
     * @return array{DownloadRefusal, ?int}
     */
    private function refusal(\Closure $fetch): array
    {
        try {
            $fetch();
        } catch (DownloadFailedException $failure) {
            return [$failure->reason, $failure->status];
        }
        self::fail('The download was not refused.');
    }

    private static function redirect(int $status, string $location): MockResponse
    {
        return new MockResponse('', ['http_code' => $status, 'response_headers' => ["location: {$location}"]]);
    }
}
