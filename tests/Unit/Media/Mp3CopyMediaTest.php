<?php

declare(strict_types=1);

namespace App\Tests\Unit\Media;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Infrastructure\Worker\NativeExecutionClientInterface;
use App\Shared\Infrastructure\Worker\NativeExecutionHandle;
use App\Tests\Support\StubAacImplementationProbe;
use App\Transcode\Application\DTO\AudioRenditionClaim;
use App\Transcode\Application\DTO\AudioRenditionInput;
use App\Transcode\Application\DTO\AudioRenditionRuntimeSnapshot;
use App\Transcode\Application\DTO\MediaWorkerIdentity;
use App\Transcode\Application\Port\AudioRenditionFormat;
use App\Transcode\Application\Port\AudioRenditionRuntimePort;
use App\Transcode\Application\Service\MediaExecutionPolicy;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use App\Transcode\Infrastructure\Transcode\AudioRenditionExecutor;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

final class Mp3CopyMediaTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/baander-mp3-copy-' . (random_bytes(6) |> bin2hex(...));
        mkdir($this->root, 0700);
    }

    protected function tearDown(): void
    {
        ProcessExecutor::configureNativeExecution(null);
        new Filesystem()->remove($this->root);
    }

    /** The sampling rates of MPEG 2.5, which old recordings of speech have, are none that MP4 names for MP3. */
    #[TestWith([8000])]
    #[TestWith([11025])]
    #[TestWith([12000])]
    #[TestWith([44100])]
    public function testAnMp3FileOfAnySamplingRateIsCopiedIntoMp4(int $rate): void
    {
        $source = $this->root . '/book.mp3';
        self::ffmpeg('-f', 'lavfi', '-i', "sine=440:r=$rate:d=2", '-c:a', 'libmp3lame', '-write_xing', '0', $source);
        $hash = (string) hash_file('xxh3', $source);
        $signature = AudioRenditionInput::copySourceSignature($source, $hash, 0, (int) filemtime($source), (int) filesize($source), AudioRenditionFormat::Mp3);
        $input = new AudioRenditionInput('book', $signature, $source, AudioRenditionFormat::Mp3, null, $this->root . '/rendition', 'copy', 0, 'mp4', $hash);
        $snapshot = new AudioRenditionRuntimeSnapshot($input->key(), $input, 'pending', 1, null, null, null, true);
        $claim = new AudioRenditionClaim($snapshot, new MediaWorkerIdentity('baander.app:worker', str_repeat('a', 32), 'media', 1), 'token');
        ProcessExecutor::configureNativeExecution($this->localExecution());
        $runtime = $this->createStub(AudioRenditionRuntimePort::class);
        $runtime->method('start')->willReturn(true);
        $runtime->method('renew')->willReturn(true);
        $runtime->method('complete')->willReturn(true);
        $runtime->method('withOwnership')->willReturnCallback(static function (AudioRenditionClaim $claim, callable $publish): bool {
            $publish();

            return true;
        });

        new AudioRenditionExecutor(
            new MediaExecutionPolicy(new DeploymentProfile()),
            $runtime,
            new NullLogger(),
            $this->createStub(SystemSettingsPortInterface::class),
            new StubAacImplementationProbe(),
            '/usr/bin/ffmpeg',
        )->run($claim, static fn (): bool => false);

        $copy = $claim->runtime->generationDirectory() . '/' . $signature;
        self::assertFileExists($copy);
        $probe = new Process(['ffprobe', '-v', 'error', '-show_entries', 'stream=codec_name,sample_rate', '-of', 'csv=p=0', $copy])->mustRun()->getOutput();
        self::assertSame("mp3,$rate", trim($probe));
    }

    /** Runs what the media worker's daemon would run. */
    private function localExecution(): NativeExecutionClientInterface
    {
        $result = [];
        $client = $this->createStub(NativeExecutionClientInterface::class);
        $client->method('submit')->willReturnCallback(static function (array $command) use (&$result): NativeExecutionHandle {
            $process = new Process($command);
            $process->run();
            $result = ['state' => 'exited', 'exitCode' => $process->getExitCode(), 'stdout' => $process->getOutput(), 'stderr' => $process->getErrorOutput()];

            return new NativeExecutionHandle(str_repeat('a', 64), 1);
        });
        $client->method('inspect')->willReturnCallback(static function () use (&$result): array {
            return $result;
        });
        $client->method('release')->willReturn(true);

        return $client;
    }

    private static function ffmpeg(string ...$arguments): void
    {
        new Process(['ffmpeg', '-nostdin', '-v', 'error', '-y', ...$arguments])->mustRun();
    }
}
