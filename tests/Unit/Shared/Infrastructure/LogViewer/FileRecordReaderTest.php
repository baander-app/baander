<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\LogViewer;

use App\Shared\Infrastructure\LogViewer\FileRecordReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FileRecordReaderTest extends TestCase
{
    private const string FIRST = "first\n  frame\n";
    private const string SECOND = "second\n  frame\n";

    private string $path;

    protected function setUp(): void
    {
        $this->path = (string) tempnam(sys_get_temp_dir(), 'baander-records-');
    }

    protected function tearDown(): void
    {
        unlink($this->path);
    }

    #[DataProvider('offsets')]
    public function testASkipEndsAtTheStartOfARecord(int $offset, int $start): void
    {
        file_put_contents($this->path, self::FIRST.self::SECOND.'third, still in wri');
        $skip = new FileRecordReader()->skip($this->path, [], $offset);
        self::assertSame($start, $skip['checkpoint']['offset']);
        self::assertSame($start, $skip['skippedBytes']);
        file_put_contents($this->path, "ting\nfourth\n", FILE_APPEND);
        $read = new FileRecordReader()->read($this->path, $skip['checkpoint']);
        self::assertSame([], $read['issues']);
        self::assertSame(substr(self::FIRST.self::SECOND."third, still in writing\n", $start), implode('', array_column($read['records'], 'raw')));
        self::assertSame($skip['checkpoint']['generation'], $read['checkpoint']['generation']);
    }

    /** @return iterable<string, array{int, int}> */
    public static function offsets(): iterable
    {
        $second = strlen(self::FIRST);
        $third = $second + strlen(self::SECOND);
        yield 'the start' => [0, 0];
        yield 'inside a record' => [3, $second];
        yield 'inside a continuation line' => [8, $second];
        yield 'inside the last record' => [$third + 4, $third];
        yield 'the end' => [$third + 19, $third];
    }

    public function testALastRecordLongerThanItsRetainedBytesIsEnteredNearItsEnd(): void
    {
        file_put_contents($this->path, self::FIRST.str_repeat('x', 50000));
        $skip = new FileRecordReader(maxRecordBytes: 10000)->skip($this->path, [], strlen(self::FIRST) + 50000);
        self::assertSame(strlen(self::FIRST) + 40000, $skip['checkpoint']['offset']);
    }

    public function testALastRecordOfManyLinesIsFoundWhole(): void
    {
        file_put_contents($this->path, self::FIRST."last\n".str_repeat("  frame of a long trace\n", 5000));
        self::assertSame(strlen(self::FIRST), new FileRecordReader()->skip($this->path, [], 100000)['skippedBytes']);
    }

    public function testASkipInAReplacedFileStartsANewGeneration(): void
    {
        file_put_contents($this->path, self::FIRST.self::SECOND);
        $checkpoint = new FileRecordReader()->skip($this->path, [], 3)['checkpoint'];
        file_put_contents($this->path, "other\nrecords\nof the same length\n");
        $skip = new FileRecordReader()->skip($this->path, $checkpoint, 20);
        self::assertNotSame($checkpoint['generation'], $skip['checkpoint']['generation']);
        self::assertSame(14, $skip['skippedBytes']);
        self::assertSame(['File generation changed; history before the observed boundary may be unavailable.'], $skip['issues']);
    }
}
