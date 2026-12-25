<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Swoole;

use App\Metadata\Infrastructure\Api\CoverArtArchive\CoverArtArchiveAdapter;
use App\Metadata\Infrastructure\Api\Discogs\DiscogsAdapter;
use App\Metadata\Infrastructure\Api\MusicBrainz\MusicBrainzAdapter;
use App\Metadata\Infrastructure\Api\Spotify\SpotifyAdapter;
use App\Metadata\Infrastructure\Api\Tmdb\TmdbAdapter;
use App\Metadata\Infrastructure\Api\Tvdb\TvdbAdapter;
use App\Notification\Domain\ValueObject\NotificationCategory;
use App\Notification\Infrastructure\Doctrine\Entity\WebhookEntity;
use App\Notification\Infrastructure\Webhook\HmacSigner;
use App\Notification\Infrastructure\Webhook\WebhookDeliveryService;
use App\Notification\Infrastructure\Webhook\WebhookDestinationPolicy;
use App\Notification\Infrastructure\Webhook\WebhookSecretCodec;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Metadata\ProviderSwitches;
use Baander\HttpClient\PublicDestinationPolicy;
use Baander\HttpClient\PublicHttpClient;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Process\Process;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Serializer\Encoder\JsonEncoder;

/**
 * The waits before a refused request is sent again last their full second although a Messenger
 * consumer's keepalive alarm arrives meanwhile; here one arrives every 50 ms.
 */
final class WaitsThroughSignalsTest extends TestCase
{
    public function testMusicBrainzBackOff(): void
    {
        $this->assertAsksAgainAfterASecond(503, '{"id":"5b11f4ce-a62d-471e-81fc-a69a8278c7da","name":"Artist"}', static fn (PublicHttpClient $http): mixed => new MusicBrainzAdapter(
            new NullLogger(),
            new JsonEncoder(),
            $http,
            new RateLimiterFactory(['id' => 'musicbrainz', 'policy' => 'no_limit'], new InMemoryStorage()),
            new CoverArtArchiveAdapter(new NullLogger(), new JsonEncoder(), $http, ProviderSwitches::allEnabled()),
            ProviderSwitches::allEnabled(),
            [1.0],
        )->lookupArtist('5b11f4ce-a62d-471e-81fc-a69a8278c7da'));
    }

    public function testDiscogsRetryAfter(): void
    {
        $this->assertAsksAgainAfterASecond(429, '{"results":[]}', static fn (PublicHttpClient $http): mixed => new DiscogsAdapter(
            'token',
            new NullLogger(),
            new JsonEncoder(),
            $http,
            ProviderSwitches::allEnabled(),
        )->searchArtist('Artist'));
    }

    public function testSpotifyRetryAfter(): void
    {
        $this->assertAsksAgainAfterASecond(429, '{"artists":{"items":[]}}', static fn (PublicHttpClient $http): mixed => new SpotifyAdapter(
            'id',
            'secret',
            new NullLogger(),
            new JsonEncoder(),
            $http,
            ProviderSwitches::allEnabled(),
        )->searchArtist('Artist'));
    }

    public function testTmdbRetryAfter(): void
    {
        $this->assertAsksAgainAfterASecond(429, '{"results":[],"total_results":0}', static fn (PublicHttpClient $http): mixed => new TmdbAdapter(
            'token',
            new NullLogger(),
            new JsonEncoder(),
            $http,
            ProviderSwitches::allEnabled(),
        )->searchMovie('Film'));
    }

    public function testTvdbRetryAfter(): void
    {
        $this->assertAsksAgainAfterASecond(429, '{"status":"success","data":{"id":10}}', static fn (PublicHttpClient $http): mixed => new TvdbAdapter(
            'key',
            $http,
            ProviderSwitches::allEnabled(),
            new ArrayAdapter(),
        )->seriesExtended(10));
    }

    public function testWebhookBackOff(): void
    {
        $secrets = new WebhookSecretCodec('test-app-secret');
        $webhook = new WebhookEntity(Uuid::generate(), $secrets->encrypt('secret'));
        $webhook->setUrl('https://hooks.baander.app/');
        $repository = self::createStub(EntityRepository::class);
        $repository->method('findAll')->willReturn([$webhook]);
        $entities = self::createStub(EntityManagerInterface::class);
        $entities->method('getRepository')->willReturn($repository);
        $answers = new MockHttpClient([new MockResponse('', ['http_code' => 503]), new MockResponse('', ['http_code' => 204])]);
        $service = new WebhookDeliveryService(
            $entities,
            $answers,
            new HmacSigner(),
            new NullLogger(),
            new WebhookDestinationPolicy(dnsResolver: static fn (string $host): array => ['1.1.1.1']),
            $secrets,
        );

        $seconds = self::secondsUnderAlarms(
            static fn () => $service->deliverAll('title', 'body', NotificationCategory::Security, 'event-id', Uuid::generate()),
        );

        self::assertSame(2, $answers->getRequestsCount());
        self::assertGreaterThanOrEqual(1.0, $seconds);
    }

    /** @param \Closure(PublicHttpClient): mixed $call */
    private function assertAsksAgainAfterASecond(int $refusal, string $body, \Closure $call): void
    {
        $answers = [
            new MockResponse('', ['http_code' => $refusal, 'response_headers' => ['Retry-After: 1']]),
            new MockResponse($body),
        ];
        $http = new MockHttpClient(static function (string $method, string $url) use (&$answers): MockResponse {
            // Spotify and TheTVDB sign in first.
            if ($method === 'POST') {
                return new MockResponse('{"status":"success","access_token":"token","expires_in":3600,"data":{"token":"token"}}');
            }

            return array_shift($answers) ?? throw new \LogicException('No answer is left for the request.');
        });
        $client = new PublicHttpClient($http, new PublicDestinationPolicy(static fn (string $host): array => ['1.1.1.1']));

        $seconds = self::secondsUnderAlarms(static fn (): mixed => $call($client));

        self::assertSame([], $answers, 'The request was sent again.');
        self::assertGreaterThanOrEqual(1.0, $seconds);
    }

    /** @param \Closure(): mixed $call */
    private static function secondsUnderAlarms(\Closure $call): float
    {
        $arrived = 0;
        $asynchronous = pcntl_async_signals(true);
        $handler = pcntl_signal_get_handler(\SIGALRM);
        pcntl_signal(\SIGALRM, static function () use (&$arrived): void {
            ++$arrived;
        });
        $alarms = new Process(['sh', '-c', 'while kill -ALRM "$0"; do sleep 0.05; done', (string) getmypid()], timeout: 30);
        $alarms->start();
        try {
            $started = hrtime(true);
            $call();
            $seconds = (hrtime(true) - $started) / 1e9;
        } finally {
            $alarms->stop(0);
            pcntl_signal(\SIGALRM, $handler);
            pcntl_async_signals($asynchronous);
        }
        self::assertGreaterThan(0, $arrived, 'No alarm arrived during the wait.');

        return $seconds;
    }
}
