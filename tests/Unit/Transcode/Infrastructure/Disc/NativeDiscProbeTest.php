<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\Disc;

use App\Shared\Infrastructure\Worker\NativeExecutionClientInterface;
use App\Shared\Infrastructure\Worker\NativeExecutionHandle;
use App\Transcode\Infrastructure\Disc\NativeDiscProbe;
use App\Transcode\Infrastructure\FFmpeg\LocalProcessTimeoutException;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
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

    public function testAConfirmedTimeoutLeavesTheDiscUnconfirmed(): void
    {
        $executor = $this->createMock(NativeExecutionClientInterface::class);
        $executor->expects(self::once())->method('submit')->willThrowException(new LocalProcessTimeoutException());
        ProcessExecutor::configureNativeExecution($executor);

        self::assertNull(new NativeDiscProbe()->probe('/media/movies', 'Film/VIDEO_TS', 'dvd'));
    }
}
