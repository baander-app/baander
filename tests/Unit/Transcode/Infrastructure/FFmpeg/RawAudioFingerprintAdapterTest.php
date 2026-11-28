<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg;

use App\Shared\Infrastructure\Worker\NativeExecutionClientInterface;
use App\Shared\Infrastructure\Worker\NativeExecutionHandle;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use App\Transcode\Infrastructure\FFmpeg\RawAudioFingerprintAdapter;
use App\Transcode\Application\Port\Intro\AudioFingerprintExtractionException;
use PHPUnit\Framework\TestCase;

final class RawAudioFingerprintAdapterTest extends TestCase
{
    protected function tearDown(): void
    {
        ProcessExecutor::configureNativeExecution(null);
    }

    public function testUsesBoundedNativeRawWordsAndAbsoluteTimelineSeek(): void
    {
        $client = $this->createMock(NativeExecutionClientInterface::class);
        $client->expects(self::once())->method('submit')->with(self::callback(static function (array $command): bool {
            self::assertContains('/media/episode.mkv', $command);
            self::assertSame('72.000000', $command[array_search('-ss', $command, true) + 1]);
            self::assertSame('0:3', $command[array_search('-map', $command, true) + 1]);
            self::assertSame('raw', $command[array_search('-fp_format', $command, true) + 1]);
            self::assertContains('-protocol_whitelist', $command);
            return true;
        }), 30)->willReturn(new NativeExecutionHandle(str_repeat('b', 64), 1));
        $client->method('inspect')->willReturn(['state' => 'exited', 'exitCode' => 0, 'stdout' => pack('V*', 0xffffffff, 123), 'stderr' => '']);
        $client->method('release')->willReturn(true);
        ProcessExecutor::configureNativeExecution($client);
        $result = new RawAudioFingerprintAdapter()->extract('/media/episode.mkv', 3, 60_000, 180_000, 12.0);
        self::assertSame([4294967295, 123], $result->words);
        self::assertEqualsWithDelta(123.8095, $result->stepMs, 0.001);
    }

    public function testRejectsIncompleteSuccessfulOutput(): void
    {
        $client = $this->createStub(NativeExecutionClientInterface::class);
        $client->method('submit')->willReturn(new NativeExecutionHandle(str_repeat('b', 64), 1));
        $client->method('inspect')->willReturn(['state' => 'exited', 'exitCode' => 0, 'stdout' => 'abc', 'stderr' => '']);
        $client->method('release')->willReturn(true);
        ProcessExecutor::configureNativeExecution($client);
        $this->expectException(\RuntimeException::class);
        new RawAudioFingerprintAdapter()->extract('/media/episode.mkv', 0, 0, 1000);
    }

    public function testExplicitDecodeFailureIsMarkedAsSourceFailure(): void
    {
        $client = $this->createStub(NativeExecutionClientInterface::class);
        $client->method('submit')->willReturn(new NativeExecutionHandle(str_repeat('b', 64), 1));
        $client->method('inspect')->willReturn(['state' => 'exited', 'exitCode' => 1, 'stdout' => '', 'stderr' => 'Invalid data found when processing input']);
        $client->method('release')->willReturn(true);
        ProcessExecutor::configureNativeExecution($client);
        try {
            new RawAudioFingerprintAdapter()->extract('/media/episode.mkv', 0, 0, 1000);
            self::fail('Invalid source bytes must fail extraction.');
        } catch (AudioFingerprintExtractionException $error) {
            self::assertTrue($error->sourceFailure);
        }
    }

    public function testRefusesOversizeWindowBeforeNativeSubmission(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new RawAudioFingerprintAdapter()->extract('/media/episode.mkv', 0, 0, 180_001);
    }
}
