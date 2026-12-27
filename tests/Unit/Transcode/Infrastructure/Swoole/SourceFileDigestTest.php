<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\Swoole;

use App\Transcode\Infrastructure\Swoole\SourceFileDigest;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SourceFileDigestTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = tempnam(sys_get_temp_dir(), 'baander-digest-');
    }

    protected function tearDown(): void
    {
        unlink($this->path);
    }

    public function testTheDigestIsTheWholeFilesXxh3AcrossPartialReadsAndOfAnEmptyFile(): void
    {
        file_put_contents($this->path, random_bytes(10_000));
        $digest = new SourceFileDigest(4_096)->digest($this->path, static function (): void {});
        self::assertSame(hash_file('xxh3', $this->path), $digest);

        file_put_contents($this->path, '');
        self::assertSame(hash('xxh3', ''), new SourceFileDigest()->digest($this->path, static function (): void {}));
    }

    public function testASourceSwappedForALinkIsNotRead(): void
    {
        $other = $this->path . '-other';
        file_put_contents($other, 'another library');
        unlink($this->path);
        symlink($other, $this->path);
        try {
            $this->expectExceptionObject(new RuntimeException('The admitted source cannot be read.'));
            new SourceFileDigest()->digest($this->path, static function (): void {});
        } finally {
            unlink($other);
        }
    }

    public function testTheCheckAndTheYieldRunOnlyOnceTheirIntervalsHavePassed(): void
    {
        // Eight reads, the last one short, so the eighth read also finds the end of the file.
        file_put_contents($this->path, random_bytes(8 * 4_096 - 100));
        [$checks, $yields] = $this->countedDigest(static fn(): int => 0);
        // A clock that stands still: the check runs before the first read, and nothing yields.
        self::assertSame([1, 0], [$checks, $yields]);

        $now = 0;
        [$checks, $yields] = $this->countedDigest(static function () use (&$now): int {
            $now += SourceFileDigest::CHECK_NANOSECONDS;

            return $now;
        });
        // A clock that passes both intervals between any two readings: both run once per read.
        self::assertSame([8, 8], [$checks, $yields]);
    }

    public function testACheckThatThrowsStopsTheDigestBeforeItsNextRead(): void
    {
        file_put_contents($this->path, random_bytes(8 * 4_096 - 100));
        $now = 0;
        $checks = 0;
        $reads = 0;
        $digest = new SourceFileDigest(
            4_096,
            static function () use (&$now): int {
                $now += SourceFileDigest::CHECK_NANOSECONDS;

                return $now;
            },
            static function () use (&$reads): void {
                ++$reads;
            },
        );

        try {
            $digest->digest($this->path, static function () use (&$checks): void {
                if (++$checks === 3) {
                    throw new RuntimeException('Stopped.');
                }
            });
            self::fail('The digest finished although its check stopped it.');
        } catch (RuntimeException $stop) {
            self::assertSame('Stopped.', $stop->getMessage());
        }
        self::assertSame(3, $checks);
        self::assertSame(2, $reads, 'Each yield follows one read; the third check stopped the digest before its read.');
    }

    public function testAnUnreadableSourceIsRefused(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The admitted source cannot be read.');
        new SourceFileDigest()->digest($this->path . '-missing', static function (): void {});
    }

    /**
     * @param \Closure(): int $clock
     * @return array{int, int} the number of checks and of yields
     */
    private function countedDigest(\Closure $clock): array
    {
        $checks = 0;
        $yields = 0;
        $digest = new SourceFileDigest(4_096, $clock, static function () use (&$yields): void {
            ++$yields;
        });
        self::assertSame(hash_file('xxh3', $this->path), $digest->digest($this->path, static function () use (&$checks): void {
            ++$checks;
        }));

        return [$checks, $yields];
    }
}
