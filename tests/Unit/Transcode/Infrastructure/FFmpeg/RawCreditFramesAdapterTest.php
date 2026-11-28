<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg;

use App\Shared\Infrastructure\Worker\NativeExecutionClientInterface;
use App\Shared\Infrastructure\Worker\NativeExecutionHandle;
use App\Transcode\Application\Port\Outro\RawCreditFrame;
use App\Transcode\Application\Port\Outro\CreditFrameExtractionException;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use App\Transcode\Infrastructure\FFmpeg\RawCreditFramesAdapter;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\MockObject\Stub;
use RuntimeException;

final class RawCreditFramesAdapterTest extends TestCase
{
    protected function tearDown(): void
    {
        ProcessExecutor::configureNativeExecution(null);
    }

    public function testMapsAbsoluteTimelineAndKeepsTheFrameAspectRatio(): void
    {
        $client = $this->createMock(NativeExecutionClientInterface::class);
        $client->expects(self::once())->method('submit')->with(self::callback(static function (array $command): bool {
            self::assertSame('72.000000', $command[array_search('-ss', $command, true) + 1]);
            self::assertSame('1', $command[array_search('-seek_timestamp', $command, true) + 1]);
            self::assertSame('1.000000', $command[array_search('-t', $command, true) + 1]);
            self::assertSame('0:v:0', $command[array_search('-map', $command, true) + 1]);
            self::assertSame('2', $command[array_search('-frames:v', $command, true) + 1]);
            self::assertSame('rawvideo', $command[array_search('-f', $command, true) + 1]);
            self::assertSame('gray', $command[array_search('-pix_fmt', $command, true) + 1]);
            self::assertStringContainsString('force_original_aspect_ratio=decrease', $command[array_search('-vf', $command, true) + 1]);
            self::assertStringContainsString('pad=320:180:', $command[array_search('-vf', $command, true) + 1]);
            self::assertContains('-protocol_whitelist', $command);
            self::assertContains('/media/episode.mkv', $command);
            return true;
        }), 30)->willReturn(new NativeExecutionHandle(str_repeat('b', 64), 1));
        $this->configureOutput($client, str_repeat("\x00", 57600) . str_repeat("\xff", 57600));
        $frames = new RawCreditFramesAdapter()->extract('/media/episode.mkv', 60_000, 1000, 12.0);
        self::assertSame([60_000, 60_500], array_column($frames, 'positionMs'));
        self::assertSame(320, $frames[0]->width);
        self::assertSame(180, $frames[0]->height);
        self::assertSame(str_repeat("\xff", 57600), $frames[1]->pixels);
    }

    public function testSplitsMaximumWindowBelowNativeOutputLimit(): void
    {
        $starts = [];
        $durations = [];
        $client = $this->createMock(NativeExecutionClientInterface::class);
        $client->expects(self::exactly(8))->method('submit')->willReturnCallback(static function (array $command, float $timeout) use (&$starts, &$durations): NativeExecutionHandle {
            $starts[] = $command[array_search('-ss', $command, true) + 1];
            $durations[] = $command[array_search('-frames:v', $command, true) + 1];
            self::assertSame(30.0, $timeout);
            return new NativeExecutionHandle(str_repeat('b', 64), 1);
        });
        $client->method('inspect')->willReturnCallback(static function () use (&$durations): array {
            $count = (int) $durations[array_key_last($durations)];
            return ['state' => 'exited', 'exitCode' => 0, 'stdout' => str_repeat("\x00", 57600 * $count), 'stderr' => ''];
        });
        $client->method('release')->willReturn(true);
        ProcessExecutor::configureNativeExecution($client);
        $frames = new RawCreditFramesAdapter()->extract('/media/episode.mkv', 3000, 60000, 4.0);
        self::assertCount(120, $frames);
        self::assertSame(['7.000000', '15.000000', '23.000000', '31.000000', '39.000000', '47.000000', '55.000000', '63.000000'], $starts);
        self::assertSame(['16', '16', '16', '16', '16', '16', '16', '8'], $durations);
        self::assertSame(62500, $frames[119]->positionMs);
    }

    #[DataProvider('invalidWindows')]
    public function testRejectsInvalidWindowsBeforeSubmitting(int $start, int $duration, float $origin): void
    {
        $client = $this->createMock(NativeExecutionClientInterface::class);
        $client->expects(self::never())->method('submit');
        ProcessExecutor::configureNativeExecution($client);
        $this->expectException(InvalidArgumentException::class);
        new RawCreditFramesAdapter()->extract('/media/episode.mkv', $start, $duration, $origin);
    }

    /** @return iterable<string, array{int, int, float}> */
    public static function invalidWindows(): iterable
    {
        yield 'negative start' => [-1, 1000, 0.0];
        yield 'empty duration' => [0, 0, 0.0];
        yield 'oversize duration' => [0, 60001, 0.0];
        yield 'nonfinite origin' => [0, 1000, INF];
        yield 'timeline overflow' => [PHP_INT_MAX, 1000, 0.0];
    }

    #[DataProvider('invalidOutputs')]
    public function testRejectsIncompleteOrOversizeOutput(string $output): void
    {
        $client = $this->createStub(NativeExecutionClientInterface::class);
        $client->method('submit')->willReturn(new NativeExecutionHandle(str_repeat('b', 64), 1));
        $this->configureOutput($client, $output);
        $this->expectException(RuntimeException::class);
        new RawCreditFramesAdapter()->extract('/media/episode.mkv', 0, 1000);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidOutputs(): iterable
    {
        yield 'incomplete frame' => ['abc'];
        yield 'too many frames' => [str_repeat("\x00", 57600 * 3)];
    }

    public function testCancellationBeforeSubmissionDoesNotStartMediaWork(): void
    {
        $client = $this->createMock(NativeExecutionClientInterface::class);
        $client->expects(self::never())->method('submit');
        ProcessExecutor::configureNativeExecution($client);
        $this->expectException(RuntimeException::class);
        new RawCreditFramesAdapter()->extract('/media/episode.mkv', 0, 1000, 0.0, static fn (): bool => false);
    }

    public function testExplicitDecodeFailureIsMarkedAsSourceFailure(): void
    {
        $client = $this->createStub(NativeExecutionClientInterface::class);
        $client->method('submit')->willReturn(new NativeExecutionHandle(str_repeat('b', 64), 1));
        $client->method('inspect')->willReturn(['state' => 'exited', 'exitCode' => 1, 'stdout' => '', 'stderr' => 'Error while decoding stream #0:0']);
        $client->method('release')->willReturn(true);
        ProcessExecutor::configureNativeExecution($client);
        try {
            new RawCreditFramesAdapter()->extract('/media/episode.mkv', 0, 1000);
            self::fail('Invalid source frames must fail extraction.');
        } catch (CreditFrameExtractionException $error) {
            self::assertTrue($error->sourceFailure);
        }
    }

    public function testNonzeroExitRejectsOutput(): void
    {
        $client = $this->createStub(NativeExecutionClientInterface::class);
        $client->method('submit')->willReturn(new NativeExecutionHandle(str_repeat('b', 64), 1));
        $client->method('inspect')->willReturn(['state' => 'exited', 'exitCode' => 1, 'stdout' => '', 'stderr' => 'missing video']);
        $client->method('release')->willReturn(true);
        ProcessExecutor::configureNativeExecution($client);
        $this->expectExceptionMessage('missing video');
        new RawCreditFramesAdapter()->extract('/media/episode.mkv', 0, 1000);
    }

    public function testFrameRejectsIncompletePixels(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new RawCreditFrame(0, 'short');
    }

    private function configureOutput(NativeExecutionClientInterface&Stub $client, string $output): void
    {
        $client->method('inspect')->willReturn(['state' => 'exited', 'exitCode' => 0, 'stdout' => $output, 'stderr' => '']);
        $client->method('release')->willReturn(true);
        ProcessExecutor::configureNativeExecution($client);
    }
}
