<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg;

use App\Shared\Infrastructure\Worker\NativeExecutionClientInterface;
use App\Shared\Infrastructure\Worker\NativeExecutionHandle;
use App\Transcode\Application\Port\Sound\SoundPicture;
use App\Transcode\Application\Port\Sound\SoundPictureException;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use App\Transcode\Infrastructure\FFmpeg\SoundPictureAdapter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SoundPictureAdapterTest extends TestCase
{
    /** @var list<string> the last command that was submitted */
    private array $command = [];

    protected function tearDown(): void
    {
        ProcessExecutor::configureNativeExecution(null);
    }

    /** @return iterable<string, array{float|null, string, string, int}> */
    public static function lengths(): iterable
    {
        yield 'a few seconds' => [10.0, '0.000', '10.000', 171];
        yield 'under a minute' => [59.9, '0.000', '30.000', 512];
        yield 'a minute' => [60.0, '30.000', '30.000', 512];
        yield 'one and a half minutes' => [100.0, '30.000', '60.000', 1024];
        yield 'a long song' => [600.0, '30.000', '120.000', 2048];
        yield 'an unknown length' => [null, '0.000', '30.000', 512];
    }

    #[DataProvider('lengths')]
    public function testTheWindowFollowsTheLengthOfTheSong(?float $seconds, string $from, string $duration, int $columns): void
    {
        $this->answer(0, str_repeat("\x20", $columns * SoundPicture::BANDS));

        $picture = new SoundPictureAdapter()->draw('/music/song.flac', 3, $seconds);

        self::assertSame($columns, $picture->columns);
        self::assertSame($from, $this->option('-ss'));
        self::assertSame($duration, $this->option('-t'));
        self::assertStringContainsString('[0:3]', $this->option('-filter_complex'));
        self::assertStringContainsString('s=' . $columns . 'x', $this->option('-filter_complex'));
        self::assertContains('-protocol_whitelist', $this->command);
        self::assertLessThanOrEqual(81_920, strlen($picture->levels));
    }

    public function testWithoutAKnownStreamTheFirstAudioStreamIsDrawn(): void
    {
        $this->answer(0, str_repeat("\x20", 512 * SoundPicture::BANDS));

        new SoundPictureAdapter()->draw('/music/song.flac', null, 45.0);

        self::assertStringContainsString('[0:a:0]', $this->option('-filter_complex'));
    }

    /** @return iterable<string, array{int, string, string, bool}> */
    public static function failures(): iterable
    {
        yield 'a file that is no audio' => [1, '', 'Invalid data found when processing input', true];
        yield 'audio that ends before the window' => [0, '', '', true];
        yield 'a command that was stopped' => [-1, '', 'Native execution deadline exceeded.', false];
        yield 'a file that went away' => [1, '', 'No such file or directory', false];
    }

    #[DataProvider('failures')]
    public function testAFailureSaysWhetherTheFileIsAtFault(int $code, string $output, string $error, bool $sourceFailure): void
    {
        $this->answer($code, $output, $error);

        try {
            new SoundPictureAdapter()->draw('/music/song.flac', 0, 200.0);
            self::fail('No picture was drawn.');
        } catch (SoundPictureException $failure) {
            self::assertSame($sourceFailure, $failure->sourceFailure);
        }
    }

    private function answer(int $code, string $output, string $error = ''): void
    {
        $client = $this->createStub(NativeExecutionClientInterface::class);
        $client->method('submit')->willReturnCallback(function (array $command): NativeExecutionHandle {
            $this->command = $command;

            return new NativeExecutionHandle(str_repeat('b', 64), 1);
        });
        $client->method('inspect')->willReturn(['state' => 'exited', 'exitCode' => $code, 'stdout' => $output, 'stderr' => $error]);
        $client->method('release')->willReturn(true);
        ProcessExecutor::configureNativeExecution($client);
    }

    private function option(string $name): string
    {
        return $this->command[(int) array_search($name, $this->command, true) + 1];
    }
}
