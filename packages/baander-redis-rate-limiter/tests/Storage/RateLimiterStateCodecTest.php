<?php

declare(strict_types=1);

namespace Baander\RedisRateLimiter\Tests\Storage;

use Baander\RedisRateLimiter\Exception\RateLimiterUnavailableException;
use Baander\RedisRateLimiter\Limiter\ContinuousTokenBucket;
use Baander\RedisRateLimiter\Storage\RateLimiterStateCodec;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\RateLimiter\Policy\SlidingWindow;
use Symfony\Component\RateLimiter\Policy\Window;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

final class RateLimiterStateCodecTest extends TestCase
{
    public function testRoundTripPreservesPolicyStateAndReservationTtl(): void
    {
        $config = $this->config();
        $codec = new RateLimiterStateCodec($config, 'test-subject');
        $state = new Window('test-subject', 60, 3);
        $state->add(5);
        $encoded = $codec->encode($state);
        $serialized = serialize($state);
        self::assertSame(self::payload($config, $serialized), $encoded);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{16}\z/', json_decode($encoded, true, 2, JSON_THROW_ON_ERROR)['config']);
        $copy = $codec->decode($encoded);
        self::assertEquals($state, $copy);
        self::assertSame(120, $copy?->getExpirationTime());
        self::assertNull($codec->decode(''));
    }

    /** @return iterable<string, array{string}> */
    public static function corruptions(): iterable
    {
        foreach (['malformed', 'incomplete object', 'wrong class', 'wrong id', 'wrong config', 'wrong interval', 'wrong limit', 'trailing bytes'] as $kind) {
            yield $kind => [$kind];
        }
    }

    #[DataProvider('corruptions')]
    public function testCorruptStateNeverBecomesAnAbsentBucket(string $kind): void
    {
        $config = $this->config();
        $state = match ($kind) {
            'wrong class' => new SlidingWindow('test-subject', 60),
            'wrong id' => new Window('other-subject', 60, 3),
            'wrong interval' => new Window('test-subject', 30, 3),
            'wrong limit' => new Window('test-subject', 60, 4),
            default => new Window('test-subject', 60, 3),
        };
        $serialized = $kind === 'incomplete object'
            ? sprintf('O:%d:"%s":0:{}', strlen(Window::class), Window::class)
            : serialize($state) . ($kind === 'trailing bytes' ? 'extra' : '');
        $payload = $kind === 'wrong config'
            ? json_encode(['config' => str_repeat('0', 16), 'state' => base64_encode($serialized)], JSON_THROW_ON_ERROR)
            : self::payload($config, $serialized);
        $this->expectException(RateLimiterUnavailableException::class);
        (new RateLimiterStateCodec($config, 'test-subject'))->decode($kind === 'malformed' ? '{' : $payload);
    }

    public function testSlidingWindowRoundTripKeepsTheStateItsLimiterSaved(): void
    {
        $config = $this->config('sliding_window');
        $storage = new InMemoryStorage();
        new RateLimiterFactory($config, $storage)->create('subject')->consume(2);
        $state = $storage->fetch('test-subject');
        self::assertInstanceOf(SlidingWindow::class, $state);

        $codec = new RateLimiterStateCodec($config, 'test-subject');

        self::assertEquals($state, $codec->decode($codec->encode($state)));
    }

    /** @return iterable<string, array{?int}> */
    public static function slidingWindowSizes(): iterable
    {
        yield 'a size other than the limit' => [4];
        yield 'no size' => [null];
    }

    #[DataProvider('slidingWindowSizes')]
    public function testSlidingWindowWithoutTheLimitAsItsSizeIsCorrupt(?int $size): void
    {
        $state = new SlidingWindow('test-subject', 60);
        if ($size !== null) {
            $state->configure($size);
        }
        $config = $this->config('sliding_window');
        $payload = self::payload($config, serialize($state));
        $this->expectException(RateLimiterUnavailableException::class);
        new RateLimiterStateCodec($config, 'test-subject')->decode($payload);
    }

    public function testTokenBucketRoundTripKeepsItsRefillMomentAndOutlivesIt(): void
    {
        $codec = new RateLimiterStateCodec($this->tokenBucketConfig(), 'test-subject');
        $state = new ContinuousTokenBucket('test-subject', microtime(true) + 2.5);
        $copy = $codec->decode($codec->encode($state));
        self::assertEquals($state, $copy);
        self::assertSame(3, $copy?->getExpirationTime());
    }

    /** @return iterable<string, array{string}> */
    public static function tokenBucketCorruptions(): iterable
    {
        foreach (['wrong class', 'wrong id', 'negative moment', 'infinite moment', 'missing moment'] as $kind) {
            yield $kind => [$kind];
        }
    }

    #[DataProvider('tokenBucketCorruptions')]
    public function testCorruptTokenBucketNeverBecomesAFullBucket(string $kind): void
    {
        $config = $this->tokenBucketConfig();
        $serialized = match ($kind) {
            'wrong class' => new Window('test-subject', 1, 1) |> serialize(...),
            'wrong id' => new ContinuousTokenBucket('other-subject', 1.0) |> serialize(...),
            'negative moment' => new ContinuousTokenBucket('test-subject', -1.0) |> serialize(...),
            'infinite moment' => new ContinuousTokenBucket('test-subject', INF) |> serialize(...),
            default => sprintf('O:%d:"%s":1:{s:2:"id";s:12:"test-subject";}', strlen(ContinuousTokenBucket::class), ContinuousTokenBucket::class),
        };
        $payload = self::payload($config, $serialized);
        $this->expectException(RateLimiterUnavailableException::class);
        new RateLimiterStateCodec($config, 'test-subject')->decode($payload);
    }

    /** @param array<string, mixed> $config */
    private static function payload(array $config, string $serialized): string
    {
        return json_encode(['config' => hash('xxh3', serialize($config)), 'state' => base64_encode($serialized)], JSON_THROW_ON_ERROR);
    }

    /** @return array{id: string, policy: string, limit: int, rate: array{interval: string, amount: int}} */
    private function tokenBucketConfig(): array
    {
        return ['id' => 'test', 'policy' => 'token_bucket', 'limit' => 1, 'rate' => ['interval' => '1 second', 'amount' => 1]];
    }

    /** @return array{id: string, policy: string, limit: int, interval: string} */
    private function config(string $policy = 'fixed_window'): array
    {
        return ['id' => 'test', 'policy' => $policy, 'limit' => 3, 'interval' => '60 seconds'];
    }
}
