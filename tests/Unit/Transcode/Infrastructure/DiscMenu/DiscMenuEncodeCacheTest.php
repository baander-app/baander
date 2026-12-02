<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\DiscMenu;

use App\Transcode\Infrastructure\DiscMenu\DiscMenuEncodeCache;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class DiscMenuEncodeCacheTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-disc-menu-encode-cache-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/session', 0o700, true);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    public function testAKeptEncodeReachesALaterPresentationAsTheSameFile(): void
    {
        $cache = $this->cache();
        $key = self::key('menu');
        $first = $this->presentation(1, 'encoded menu');

        self::assertFalse($cache->restore($key, $this->directory . '/session/presentation-2.mp4'));
        $cache->store($key, $first);
        self::assertTrue($cache->restore($key, $this->directory . '/session/presentation-2.mp4'));

        self::assertSame('encoded menu', file_get_contents($this->directory . '/session/presentation-2.mp4'));
        self::assertSame(fileinode($first), fileinode($this->directory . '/session/presentation-2.mp4'), 'A hard link, not a copy.');
        $listing = array_diff(scandir($this->directory . '/session') ?: [], ['.', '..']) |> array_values(...);
        self::assertSame(['presentation-1.mp4', 'presentation-2.mp4'], $listing, 'No partial file stays behind.');
    }

    public function testTheLeastRecentlyUsedEncodesLeaveOnceTheLimitIsPassed(): void
    {
        $cache = $this->cache(limitBytes: 12);
        $cache->store(self::key('a'), $this->presentation(1, 'aaaaaa'));
        $cache->store(self::key('b'), $this->presentation(2, 'bbbbbb'));
        touch($this->entry('a'), time() - 100);
        touch($this->entry('b'), time() - 50);
        self::assertTrue($cache->restore(self::key('a'), $this->directory . '/session/presentation-3.mp4'), 'A restore marks the encode used.');

        $cache->store(self::key('c'), $this->presentation(4, 'cccccc'));

        self::assertFileExists($this->entry('a'));
        self::assertFileDoesNotExist($this->entry('b'));
        self::assertFileExists($this->entry('c'));
        self::assertFileExists($this->directory . '/session/presentation-2.mp4', 'A session keeps its link to an encode the cache let go.');
    }

    public function testTheEncodeJustKeptStaysEvenAloneAboveTheLimit(): void
    {
        $cache = $this->cache(limitBytes: 1);

        $cache->store(self::key('large'), $this->presentation(1, 'larger than the limit'));

        self::assertFileExists($this->entry('large'));
    }

    public function testAPartialEntryAWorkerLeftBehindGoesAfterAnHour(): void
    {
        $cache = $this->cache();
        $cache->store(self::key('first'), $this->presentation(1, 'menu'));
        $abandoned = $this->directory . '/encodes/' . self::key('abandoned') . '.0a0b0c0d.part';
        $current = $this->directory . '/encodes/' . self::key('current') . '.0e0f1011.part';
        file_put_contents($abandoned, 'half');
        touch($abandoned, time() - 7200);
        file_put_contents($current, 'half');

        $cache->store(self::key('second'), $this->presentation(2, 'menu'));

        self::assertFileDoesNotExist($abandoned);
        self::assertFileExists($current, 'Another worker may still be storing it.');
    }

    public function testAKeyIsAHexDigest(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->cache()->restore('../session/presentation-1', $this->directory . '/session/presentation-9.mp4');
    }

    private function cache(int $limitBytes = DiscMenuEncodeCache::LIMIT_BYTES): DiscMenuEncodeCache
    {
        return new DiscMenuEncodeCache($this->directory . '/encodes', $limitBytes);
    }

    private function presentation(int $sequence, string $bytes): string
    {
        $path = sprintf('%s/session/presentation-%d.mp4', $this->directory, $sequence);
        file_put_contents($path, $bytes);

        return $path;
    }

    private function entry(string $name): string
    {
        return $this->directory . '/encodes/' . self::key($name) . '.mp4';
    }

    private static function key(string $name): string
    {
        return hash('sha256', $name);
    }
}
