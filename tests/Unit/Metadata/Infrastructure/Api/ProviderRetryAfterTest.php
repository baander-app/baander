<?php

declare(strict_types=1);

namespace App\Tests\Unit\Metadata\Infrastructure\Api;

use App\Metadata\Infrastructure\Api\Discogs\DiscogsAdapter;
use App\Metadata\Infrastructure\Api\Spotify\SpotifyAdapter;
use App\Metadata\Infrastructure\Api\Tmdb\TmdbAdapter;
use App\Metadata\Infrastructure\Api\Tvdb\TvdbAdapter;
use App\Tests\Fixtures\Metadata\ProviderSwitches;
use Baander\HttpClient\PublicDestinationPolicy;
use Baander\HttpClient\PublicHttpClient;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Serializer\Encoder\JsonEncoder;

/**
 * A provider that asks for a pause is asked again once, after the pause; a pause longer than the
 * adapter waits for fails the call at once.
 */
final class ProviderRetryAfterTest extends TestCase
{
    /** @param \Closure(PublicHttpClient): mixed $call */
    #[DataProvider('providers')]
    public function testALongPauseIsNotWaitedOut(\Closure $call, string $host, string $body): void
    {
        $inAnHour = new DateTimeImmutable('+1 hour', new DateTimeZone('UTC'))->format('D, d M Y H:i:s \G\M\T');
        foreach (['43200', $inAnHour] as $retryAfter) {
            $answers = [
                new MockResponse('Too many requests', ['http_code' => 429, 'response_headers' => ['Retry-After: ' . $retryAfter]]),
                new MockResponse($body),
            ];

            [$requests, $failed] = self::search($call, $host, static function () use (&$answers): MockResponse {
                return array_shift($answers) ?? throw new \LogicException('No answer is left for the request.');
            });

            self::assertSame(1, $requests, $retryAfter);
            self::assertTrue($failed, $retryAfter);
        }
    }

    /** @param \Closure(PublicHttpClient): mixed $call */
    #[DataProvider('providers')]
    public function testAPauseUntilADateThatHasPassedIsOver(\Closure $call, string $host, string $body): void
    {
        $answers = [
            new MockResponse('', ['http_code' => 429, 'response_headers' => ['Retry-After: Sun, 15 Nov 2026 12:10:00 GMT']]),
            new MockResponse($body),
        ];

        [$requests, $failed] = self::search($call, $host, static function () use (&$answers): MockResponse {
            return array_shift($answers) ?? throw new \LogicException('No answer is left for the request.');
        });

        self::assertSame(2, $requests);
        self::assertFalse($failed);
    }

    public function testDiscogsAnsweringSomethingOtherThanJsonFindsNothing(): void
    {
        [$requests, $failed] = self::search(self::discogs(...), 'api.discogs.com', static fn (): MockResponse => new MockResponse('<html>'));

        self::assertSame(1, $requests);
        self::assertTrue($failed);
    }

    /** @return iterable<string, array{\Closure(PublicHttpClient): mixed, string, string}> a search that answers nothing or throws when it fails, the API's host and a body with a result */
    public static function providers(): iterable
    {
        yield 'Discogs' => [self::discogs(...), 'api.discogs.com', '{"results":[{"id":1,"title":"Artist"}]}'];
        yield 'Spotify' => [
            static fn (PublicHttpClient $http): array => new SpotifyAdapter('id', 'secret', new NullLogger(), new JsonEncoder(), $http, ProviderSwitches::allEnabled())
                ->searchArtist('Artist'),
            'api.spotify.com',
            '{"artists":{"items":[{"id":"1","name":"Artist"}]}}',
        ];
        yield 'TMDB' => [
            static fn (PublicHttpClient $http): mixed => new TmdbAdapter('token', new NullLogger(), new JsonEncoder(), $http, ProviderSwitches::allEnabled())
                ->searchMovie('Film')->first(),
            'api.themoviedb.org',
            '{"results":[{"id":1,"title":"Film"}],"total_results":1}',
        ];
        yield 'TheTVDB' => [
            static fn (PublicHttpClient $http): array => new TvdbAdapter('key', $http, ProviderSwitches::allEnabled(), new ArrayAdapter())
                ->seriesExtended(10),
            'api4.thetvdb.com',
            '{"status":"success","data":{"id":10,"name":"Show"}}',
        ];
    }

    /** @return list<object> */
    private static function discogs(PublicHttpClient $http): array
    {
        return new DiscogsAdapter('token', new NullLogger(), new JsonEncoder(), $http, ProviderSwitches::allEnabled())
            ->searchArtist('Artist')->artists;
    }

    /**
     * Runs one search against mocked answers; sign-in requests succeed and are not counted.
     *
     * @param \Closure(PublicHttpClient): mixed $call
     * @param \Closure(): MockResponse          $answer the answer to each request to the API's host
     *
     * @return array{int, bool} the requests sent to the API and whether the search failed or found nothing
     */
    private static function search(\Closure $call, string $host, \Closure $answer): array
    {
        $requests = 0;
        $http = new MockHttpClient(static function (string $method, string $url) use ($host, $answer, &$requests): MockResponse {
            if (parse_url($url, PHP_URL_HOST) !== $host || str_ends_with($url, '/login')) {
                return new MockResponse('{"status":"success","access_token":"token","expires_in":3600,"data":{"token":"token"}}');
            }
            ++$requests;

            return $answer();
        });
        try {
            $found = $call(new PublicHttpClient($http, new PublicDestinationPolicy(static fn (string $name): array => ['1.1.1.1'])));
        } catch (\RuntimeException) {
            $found = null;
        }

        return [$requests, $found === null || $found === []];
    }
}
