<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\Disc;

use App\Shared\Infrastructure\Worker\NativeExecutionClientInterface;
use App\Shared\Infrastructure\Worker\NativeExecutionHandle;
use App\Transcode\Infrastructure\Disc\NativeDiscProbe;
use App\Transcode\Infrastructure\FFmpeg\LocalProcessTimeoutException;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

final class NativeDiscProbeTest extends TestCase
{
    protected function tearDown(): void
    {
        ProcessExecutor::configureNativeExecution(null);
    }

    public function testAnUnclassifiedImageUsesTheFirstRecognizedDiscFormat(): void
    {
        $client = $this->createMock(NativeExecutionClientInterface::class);
        $handle = new NativeExecutionHandle(str_repeat('a', 64), 1);
        $calls = [];
        $client->expects(self::exactly(2))->method('submit')->willReturnCallback(
            static function (array $command, float $timeout) use (&$calls, $handle): NativeExecutionHandle {
                $calls[] = $command;
                self::assertSame(10.0, $timeout);

                return $handle;
            },
        );
        $client->method('inspect')->willReturnOnConsecutiveCalls(
            ['state' => 'exited', 'exitCode' => 1, 'stdout' => ''],
            [
                'state' => 'exited',
                'exitCode' => 0,
                'stdout' => '{"format":"bluray","titles":[{"key":"bluray:playlist:00004","number":4,"duration":2,"chapters":[{"number":1,"start":0,"end":2}]}]}',
            ],
        );
        $client->expects(self::exactly(2))->method('release')->with($handle)->willReturn(true);
        ProcessExecutor::configureNativeExecution($client);

        $probe = new NativeDiscProbe()->probe('/media/movies', 'Film/Disc 1.iso', null);

        self::assertSame([
            ['/usr/bin/baander-disc-probe', 'dvd', '/media/movies', 'Film/Disc 1.iso'],
            ['/usr/bin/baander-disc-probe', 'bluray', '/media/movies', 'Film/Disc 1.iso'],
        ], $calls);
        self::assertSame([
            'format' => 'bluray',
            'titles' => [[
                'key' => 'bluray:playlist:00004',
                'number' => 4,
                'duration' => 2.0,
                'chapters' => [['number' => 1, 'start' => 0.0, 'end' => 2.0]],
            ]],
        ], $probe);
    }

    public function testAChapterOutsideTheTitleTimelineIsRefused(): void
    {
        $client = $this->createMock(NativeExecutionClientInterface::class);
        $handle = new NativeExecutionHandle(str_repeat('b', 64), 1);
        $client->expects(self::once())->method('submit')->with(
            ['/usr/bin/baander-disc-probe', 'dvd', '/media/movies', 'Film/VIDEO_TS'],
            10.0,
        )->willReturn($handle);
        $client->method('inspect')->willReturn([
            'state' => 'exited',
            'exitCode' => 0,
            'stdout' => '{"format":"dvd","titles":[{"key":"dvd:title:1","number":1,"duration":2,"chapters":[{"number":1,"start":1,"end":3}]}]}',
        ]);
        $client->expects(self::once())->method('release')->willReturn(true);
        ProcessExecutor::configureNativeExecution($client);

        $this->expectException(UnexpectedValueException::class);
        new NativeDiscProbe()->probe('/media/movies', 'Film/VIDEO_TS', 'dvd');
    }

    public function testADvdTitleKeepsItsEntryPoints(): void
    {
        $probe = $this->probeDvd('{"format":"dvd","titles":[{"key":"dvd:title:1","number":1,"duration":60,"chapters":[{"number":1,"start":0,"end":60}],'
            . '"linear":true,"entryPoints":[{"search":0,"start":0.1},{"search":29.7,"start":31.1}]},'
            . '{"key":"dvd:title:2","number":2,"duration":0.5,"chapters":[{"number":1,"start":0,"end":0.5}],"linear":false,"entryPoints":[]}]}');

        self::assertSame(
            [['search' => 0.0, 'start' => 0.1], ['search' => 29.7, 'start' => 31.1]],
            $probe['titles'][0]['entryPoints'] ?? null,
        );
        self::assertSame([], $probe['titles'][1]['entryPoints'] ?? null);
        self::assertSame([true, false], [$probe['titles'][0]['linear'] ?? null, $probe['titles'][1]['linear'] ?? null]);
    }

    public function testALinearFlagThatIsNoBooleanIsRefused(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->probeDvd('{"format":"dvd","titles":[{"key":"dvd:title:1","number":1,"duration":60,"chapters":[{"number":1,"start":0,"end":60}],"linear":1}]}');
    }

    public function testEntryPointsOutOfOrderAreRefused(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->probeDvd('{"format":"dvd","titles":[{"key":"dvd:title:1","number":1,"duration":60,"chapters":[{"number":1,"start":0,"end":60}],'
            . '"entryPoints":[{"search":30,"start":31},{"search":29,"start":32}]}]}');
    }

    public function testABlurayPlaylistKeepsItsByteOffsetsAndKeyframeGap(): void
    {
        $probe = $this->probe('{"format":"bluray","titles":[{"key":"bluray:playlist:00000","number":0,"duration":12.012,'
            . '"chapters":[{"number":1,"start":0,"end":12.012}],"entryPoints":[{"offset":768,"start":0},{"offset":7936512,"start":4.000711111}],'
            . '"keyframeGap":1.006933333},{"key":"bluray:playlist:00001","number":1,"duration":0.5,"chapters":[],"entryPoints":[]}]}', 'bluray');

        self::assertSame(
            [['offset' => 768, 'start' => 0.0], ['offset' => 7936512, 'start' => 4.000711111]],
            $probe['titles'][0]['entryPoints'] ?? null,
        );
        self::assertSame(1.006933333, $probe['titles'][0]['keyframeGap'] ?? null);
        self::assertSame([], $probe['titles'][1]['entryPoints'] ?? null);
        self::assertArrayNotHasKey('keyframeGap', $probe['titles'][1]);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidBlurayEntryTables(): iterable
    {
        yield 'offsets out of order' => ['"entryPoints":[{"offset":7936512,"start":0},{"offset":768,"start":4}],"keyframeGap":1'];
        yield 'a time offset' => ['"entryPoints":[{"search":0,"start":0}],"keyframeGap":1'];
        yield 'a fractional offset' => ['"entryPoints":[{"offset":768.5,"start":0}],"keyframeGap":1'];
        yield 'past the title' => ['"entryPoints":[{"offset":768,"start":13}],"keyframeGap":1'];
        yield 'without a keyframe gap' => ['"entryPoints":[{"offset":768,"start":0}]'];
        yield 'a gap without entry points' => ['"entryPoints":[],"keyframeGap":1'];
        yield 'a gap of zero' => ['"entryPoints":[{"offset":768,"start":0}],"keyframeGap":0'];
    }

    #[DataProvider('invalidBlurayEntryTables')]
    public function testAnInvalidBlurayEntryTableIsRefused(string $table): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->probe('{"format":"bluray","titles":[{"key":"bluray:playlist:00000","number":0,"duration":12.012,'
            . '"chapters":[{"number":1,"start":0,"end":12.012}],' . $table . '}]}', 'bluray');
    }

    public function testAConfirmedTimeoutLeavesTheDiscUnconfirmed(): void
    {
        $executor = $this->createMock(NativeExecutionClientInterface::class);
        $executor->expects(self::once())->method('submit')->willThrowException(new LocalProcessTimeoutException());
        ProcessExecutor::configureNativeExecution($executor);

        self::assertNull(new NativeDiscProbe()->probe('/media/movies', 'Film/VIDEO_TS', 'dvd'));
    }

    /** @return array{format: 'dvd'|'bluray', titles: list<array<string, mixed>>}|null */
    private function probeDvd(string $stdout): ?array
    {
        return $this->probe($stdout, 'dvd');
    }

    /**
     * @param 'dvd'|'bluray' $format
     * @return array{format: 'dvd'|'bluray', titles: list<array<string, mixed>>}|null
     */
    private function probe(string $stdout, string $format): ?array
    {
        $client = $this->createStub(NativeExecutionClientInterface::class);
        $client->method('submit')->willReturn(new NativeExecutionHandle(str_repeat('c', 64), 1));
        $client->method('inspect')->willReturn(['state' => 'exited', 'exitCode' => 0, 'stdout' => $stdout]);
        $client->method('release')->willReturn(true);
        ProcessExecutor::configureNativeExecution($client);

        return new NativeDiscProbe()->probe('/media/movies', $format === 'dvd' ? 'Film/VIDEO_TS' : 'Film/BDMV', $format);
    }
}
