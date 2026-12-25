<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\Subtitle;

use App\Catalog\Application\Dto\VideoSourceMetadata;
use App\Catalog\Application\Dto\VideoSubtitleAsset;
use App\Catalog\Application\Port\VideoPortInterface;
use App\Catalog\Domain\Model\Video;
use App\Catalog\Domain\Service\VideoName\SidecarName;
use App\Catalog\Infrastructure\VideoSubtitleInventory;
use App\Library\Application\Port\LibraryMediaFileResolverInterface;
use App\Library\Application\Port\LibraryMediaFilesInterface;
use App\Library\Application\Port\VideoSidecarIndexInterface;
use App\Library\Domain\Model\Library;
use App\Library\Domain\Repository\LibraryRepositoryInterface;
use App\Library\Domain\Repository\LibraryFileIndexRepositoryInterface;
use App\Library\Domain\ValueObject\LibrarySlug;
use App\Library\Domain\ValueObject\LibraryPath;
use App\Library\Domain\ValueObject\LibraryType;
use App\Library\Infrastructure\Filesystem\LibraryMediaFiles;
use App\Library\Infrastructure\Filesystem\MediaFileGuard;
use App\Shared\Domain\ValueObject\FilesystemType;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\MockClock;
use Psr\Log\NullLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\DiscFormat;
use App\Shared\Domain\ValueObject\DiscTitle;
use App\Transcode\Application\Command\PrepareSubtitleAsset;
use App\Shared\Infrastructure\Worker\NativeExecutionClientInterface;
use App\Shared\Infrastructure\Worker\NativeExecutionHandle;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use App\Transcode\Infrastructure\Subtitle\SubtitleAssetPreparation;
use App\Transcode\Infrastructure\Subtitle\SubtitleAssetWorker;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\MessageBusInterface;

final class SubtitleAssetPreparationTest extends TestCase
{
    private const string QUALIFICATION = __DIR__ . '/../../../../Fixtures/Transcode/Subtitles/media/qualification.mkv';

    private const array TEXT_STREAMS = [
        's2' => ['codec' => 'subrip', 'streamIndex' => 2],
        's3' => ['codec' => 'ass', 'streamIndex' => 3],
        's4' => ['codec' => 'ass', 'streamIndex' => 4],
        's5' => ['codec' => 'webvtt', 'streamIndex' => 5],
    ];

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-subtitles-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
        file_put_contents($this->directory . '/source', 'source');
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    public function testConcurrentRequestsJoinOneFillAndWebVttSettingsSurvive(): void
    {
        $contents = "WEBVTT\n\n00:00:06.000 --> 00:00:08.000 line:15% position:30% align:start\nCue\n";
        $command = null;
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')->willReturnCallback(static function (object $message) use (&$command): Envelope {
            $command = $message;
            return new Envelope($message);
        });
        $files = $this->createMock(LibraryMediaFilesInterface::class);
        $files->expects(self::once())->method('readSidecar')->willReturn($contents);
        $preparation = new SubtitleAssetPreparation($bus, $files, $this->directory . '/cache');
        $asset = $this->asset();
        self::assertNull($preparation->prepare($asset));
        self::assertNull($preparation->prepare($asset));
        self::assertInstanceOf(PrepareSubtitleAsset::class, $command);
        $data = json_decode($command->payload, true, flags: JSON_THROW_ON_ERROR);
        file_put_contents($data['output'] . '.part', 'partial');
        self::assertNull($preparation->prepare($asset));
        (new SubtitleAssetWorker())->handle($command->payload);
        $path = $preparation->prepare($asset);
        self::assertNotNull($path);
        self::assertMatchesRegularExpression('~/cache/[0-9a-f]{32}/[0-9a-f]{32}\.vtt$~D', $path);
        self::assertSame($contents, file_get_contents($path));
        self::assertSame($path, $preparation->prepare($asset));
    }

    public function testTheSidecarDigestTheInventoryRecordsAuthorizesTheBytesPreparationReads(): void
    {
        $videoPath = $this->directory . '/Movie.mkv';
        $sidecarPath = $this->directory . '/Movie.en.vtt';
        $contents = "WEBVTT\n\n00:01.000 --> 00:03.000\nFirst\n";
        file_put_contents($videoPath, 'video');
        file_put_contents($sidecarPath, $contents);
        $asset = $this->listed($videoPath, $sidecarPath);
        self::assertNotNull($asset->sidecarContentDigest);
        $command = null;
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')->willReturnCallback(static function (object $message) use (&$command): Envelope {
            $command = $message;
            return new Envelope($message);
        });
        $files = $this->createStub(LibraryMediaFilesInterface::class);
        $files->method('readSidecar')->willReturnCallback(static fn(): string => (string) file_get_contents($sidecarPath));
        $preparation = new SubtitleAssetPreparation($bus, $files, $this->directory . '/cache');

        file_put_contents($sidecarPath, str_replace('First', 'Later', $contents));
        try {
            $preparation->prepare($asset);
            self::fail('Bytes other than the listed ones were prepared under its grant.');
        } catch (\RuntimeException $error) {
            self::assertSame('The authorized subtitle sidecar changed.', $error->getMessage());
        }
        file_put_contents($sidecarPath, $contents);
        self::assertNull($preparation->prepare($asset));
        self::assertInstanceOf(PrepareSubtitleAsset::class, $command);
        new SubtitleAssetWorker()->handle($command->payload);
        self::assertSame($contents, file_get_contents((string) $preparation->prepare($asset)));
    }

    public function testChangedRevisionQueuesAnotherAssetWithoutPublishingOldBytes(): void
    {
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::exactly(2))->method('dispatch')->willReturnCallback(static fn(object $message): Envelope => new Envelope($message));
        $files = $this->createMock(LibraryMediaFilesInterface::class);
        $files->expects(self::atLeastOnce())->method('readSidecar')->willReturn("WEBVTT\n\n");
        $preparation = new SubtitleAssetPreparation($bus, $files, $this->directory . '/cache');
        self::assertNull($preparation->prepare($this->asset('first')));
        self::assertNull($preparation->prepare($this->asset('second')));
    }

    public function testMalformedOutputNeverBecomesVisibleAndFailedLeaseIsReleased(): void
    {
        $command = null;
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')->willReturnCallback(static function (object $message) use (&$command): Envelope {
            $command = $message;
            return new Envelope($message);
        });
        $files = $this->createMock(LibraryMediaFilesInterface::class);
        $files->expects(self::atLeastOnce())->method('readSidecar')->willReturn('invalid VTT');
        $preparation = new SubtitleAssetPreparation($bus, $files, $this->directory . '/cache');
        $preparation->prepare($this->asset());
        try {
            (new SubtitleAssetWorker())->handle($command->payload);
            self::fail('Malformed VTT was accepted.');
        } catch (\RuntimeException) {
            $data = json_decode($command->payload, true, flags: JSON_THROW_ON_ERROR);
            self::assertFileDoesNotExist($data['output']);
            self::assertSame([], glob($data['output'] . '.part-*'));
            self::assertFileDoesNotExist($data['output'] . '.pending');
            self::assertFileExists($data['output'] . '.failed');
        }
    }

    public function testEmbeddedTextAndFontExtractionKeepTimelineAndAuthoredStyles(): void
    {
        $source = dirname(__DIR__, 4) . '/Fixtures/Transcode/Subtitles/media/qualification.mkv';
        foreach ([2 => ['subrip', 'vtt'], 3 => ['ass', 'ass'], 4 => ['ssa', 'ass'], 8 => ['ttf', 'font']] as $stream => [$codec, $format]) {
            $output = $this->directory . '/stream-' . $stream . '.' . $format;
            $payload = json_encode([
                'source' => $source,
                'sourceIdentity' => SubtitleAssetPreparation::fingerprint($source),
                'output' => $output,
                'format' => $format,
                'codec' => $codec,
                'sidecar' => false,
                'streamIndex' => $stream,
                'origin' => 0.0,
            ], JSON_THROW_ON_ERROR);
            (new SubtitleAssetWorker())->handle($payload);
            self::assertFileExists($output);
            $contents = file_get_contents($output);
            if ($format === 'vtt') {
                self::assertStringContainsString('00:01.000 --> 00:03.000', $contents);
                self::assertStringContainsString('NATIVE MARK 1', $contents);
            } elseif ($format === 'ass') {
                self::assertMatchesRegularExpression('/\[V4\+? Styles\]/', $contents);
                self::assertStringContainsString('Baander Qualification', $contents);
                self::assertStringContainsString('\\pos(64,54)', $contents);
            } else {
                self::assertSame(file_get_contents(dirname($source, 2) . '/qualification.ttf'), $contents);
            }
        }
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function filesFromBeforeUnicode(): iterable
    {
        yield 'a SubRip file named Russian' => ['Movie.ru.srt', 'windows-1251', "1\n00:00:01,000 --> 00:00:03,000\nГде ты был?\n"];
        yield 'a SubRip file of no named language' => ['Movie.srt', 'windows-1252', "1\n00:00:01,000 --> 00:00:03,000\nHvor går du hen, Søren?\n"];
        yield 'a WebVTT file named Polish' => ['Movie.pl.vtt', 'windows-1250', "WEBVTT\n\n00:01.000 --> 00:03.000\nProszę cię, Łukasz\n"];
        yield 'a script in UTF-16' => ['Movie.ja.ass', 'UTF-16', "[Script Info]\nScriptType: v4.00+\n\n[V4+ Styles]\nFormat: Name, Fontname, Fontsize\nStyle: Default,Arial,20\n\n[Events]\nFormat: Layer, Start, End, Style, Text\nDialogue: 0,0:00:01.00,0:00:03.00,Default,家に帰ります\n"];
    }

    #[DataProvider('filesFromBeforeUnicode')]
    public function testAFileThatIsNotUtf8IsPreparedInTheEncodingOfItsLanguage(string $name, string $encoding, string $contents): void
    {
        file_put_contents($this->directory . '/Movie.mkv', 'video');
        file_put_contents($this->directory . '/' . $name, (string) \UConverter::transcode($contents, $encoding, 'UTF-8'));
        $asset = $this->listed($this->directory . '/Movie.mkv', $this->directory . '/' . $name);
        $command = null;
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (object $message) use (&$command): Envelope {
            $command = $message;
            return new Envelope($message);
        });
        $files = $this->createStub(LibraryMediaFilesInterface::class);
        $files->method('readSidecar')->willReturnCallback(static fn (Uuid $library, string $path): string => (string) file_get_contents($path));
        $preparation = new SubtitleAssetPreparation($bus, $files, $this->directory . '/cache');
        self::assertNull($preparation->prepare($asset));
        self::assertInstanceOf(PrepareSubtitleAsset::class, $command);

        new SubtitleAssetWorker()->handle($command->payload);

        $lines = explode("\n", trim($contents));
        $spoken = array_last($lines) |> (static fn (string $line): string => array_last(explode(',Default,', $line)));
        self::assertStringContainsString($spoken, (string) file_get_contents((string) $preparation->prepare($asset)));
    }

    public function testNativeFailureReleasesTheLeaseAndRetryPublishesFreshOutput(): void
    {
        $commands = [];
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::exactly(2))->method('dispatch')->willReturnCallback(static function (object $message) use (&$commands): Envelope {
            $commands[] = $message;
            return new Envelope($message);
        });
        $files = $this->createStub(LibraryMediaFilesInterface::class);
        $files->method('readSidecar')->willReturn("1\n00:00:01,000 --> 00:00:03,000\nRetried cue\n");
        $base = $this->asset();
        $asset = new VideoSubtitleAsset(
            $base->source,
            $base->key,
            'subrip',
            'sidecar',
            'srt-revision',
            libraryId: $base->libraryId,
            relativePath: 'movie.en.srt',
            resolvedPath: $base->resolvedPath,
        );
        $preparation = new SubtitleAssetPreparation($bus, $files, $this->directory . '/cache');
        self::assertNull($preparation->prepare($asset));
        $data = json_decode($commands[0]->payload, true, flags: JSON_THROW_ON_ERROR);
        try {
            (new SubtitleAssetWorker('/bin/false'))->handle($commands[0]->payload);
            self::fail('A failed native process was accepted.');
        } catch (\RuntimeException) {
            self::assertFileDoesNotExist($data['output']);
            self::assertFileDoesNotExist($data['output'] . '.pending');
        }
        touch($data['output'] . '.failed', time() - 301);
        clearstatcache();
        self::assertNull($preparation->prepare($asset));
        (new SubtitleAssetWorker())->handle($commands[1]->payload);
        self::assertStringContainsString('Retried cue', file_get_contents($preparation->prepare($asset)));
    }

    public function testSourceReplacementDuringPreparationCannotPublishAnAsset(): void
    {
        $source = $this->directory . '/replaced.vtt';
        file_put_contents($source, "WEBVTT\n\n00:01.000 --> 00:03.000\nOriginal\n");
        $payload = json_encode([
            'source' => $source,
            'sourceIdentity' => SubtitleAssetPreparation::fingerprint($source),
            'output' => $this->directory . '/result.vtt',
            'format' => 'vtt', 'codec' => 'webvtt', 'sidecar' => true, 'streamIndex' => null, 'origin' => null,
        ], JSON_THROW_ON_ERROR);
        file_put_contents($source, "WEBVTT\n\nChanged\n");
        try {
            (new SubtitleAssetWorker())->handle($payload);
            self::fail('A replaced source was published.');
        } catch (\RuntimeException) {
            self::assertFileDoesNotExist($this->directory . '/result.vtt');
            self::assertSame([], glob($this->directory . '/result.vtt.part-*'));
        }
    }

    public function testAnExpiredQueueMarkerCannotReplaceAnActiveWorkerLease(): void
    {
        $command = null;
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')->willReturnCallback(static function (object $message) use (&$command): Envelope {
            $command = $message;
            return new Envelope($message);
        });
        $files = $this->createStub(LibraryMediaFilesInterface::class);
        $files->method('readSidecar')->willReturn("WEBVTT\n\n");
        $preparation = new SubtitleAssetPreparation($bus, $files, $this->directory . '/cache');
        $asset = $this->asset();
        self::assertNull($preparation->prepare($asset));
        $data = json_decode($command->payload, true, flags: JSON_THROW_ON_ERROR);
        touch($data['output'] . '.pending', time() - 151);
        clearstatcache();
        $lease = fopen($data['output'] . '.lock', 'c');
        flock($lease, LOCK_EX);
        try {
            self::assertNull($preparation->prepare($asset));
            self::assertFileExists($data['source']);
            self::assertFileExists($data['output'] . '.pending');
        } finally {
            flock($lease, LOCK_UN);
            fclose($lease);
        }
    }

    public function testOneSourceCannotQueueUnboundedDifferentTracks(): void
    {
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::exactly(4))->method('dispatch')->willReturnCallback(static fn(object $message): Envelope => new Envelope($message));
        $files = $this->createStub(LibraryMediaFilesInterface::class);
        $files->method('readSidecar')->willReturn("WEBVTT\n\n");
        $preparation = new SubtitleAssetPreparation($bus, $files, $this->directory . '/cache');
        $base = $this->asset();
        for ($index = 0; $index < 20; ++$index) {
            $asset = new VideoSubtitleAsset(
                $base->source,
                'track-' . $index,
                'webvtt',
                'sidecar',
                'revision-' . $index,
                libraryId: $base->libraryId,
                relativePath: 'movie.en.vtt',
                resolvedPath: $base->resolvedPath,
            );
            self::assertNull($preparation->prepare($asset));
        }
        self::assertCount(4, glob($this->directory . '/cache/*/*.pending'));
    }

    public function testASourceWithManyLargeFontsStillPreparesItsSubtitle(): void
    {
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')->willReturnCallback(static fn(object $message): Envelope => new Envelope($message));
        $preparation = new SubtitleAssetPreparation($bus, $this->createStub(LibraryMediaFilesInterface::class), $this->directory . '/cache');
        $asset = self::embedded($this->asset()->source);
        $directory = $this->directory . '/cache/' . hash('xxh128', $asset->source->videoId->toString() . $asset->source->hash . SubtitleAssetPreparation::fingerprint($asset->source->filePath));
        mkdir($directory, recursive: true);
        foreach (range(1, 8) as $font) {
            self::sparseFile($directory . '/' . $font . '.font', 15 * 1024 * 1024);
        }

        self::assertNull($preparation->prepare($asset));
        self::assertCount(1, glob($directory . '/*.vtt.pending') ?: []);
    }

    #[TestWith([null], 'the whole film')]
    #[TestWith([0.0], 'the blocks its index lists')]
    public function testOneReadingOfAVideoWritesEveryTextTrackItHolds(?float $startTime): void
    {
        $commands = [];
        $preparation = $this->collecting($commands);
        $path = $this->directory . '/film.mkv';
        copy(self::QUALIFICATION, $path);

        self::assertNull($preparation->prepare(self::track($path, 's2', startTime: $startTime)));
        self::assertNull($preparation->prepare(self::track($path, 's5')), 'A track whose writing waits is not queued again.');
        self::assertCount(1, $commands);
        new SubtitleAssetWorker()->handle($commands[0]->payload);

        $marks = ['s2' => 'NATIVE MARK 1', 's3' => ',60,&H0000FFFF,', 's4' => ',60,65280,', 's5' => 'WEBVTT MARK 1'];
        self::assertSame(array_keys(self::TEXT_STREAMS), array_keys($marks));
        foreach ($marks as $key => $mark) {
            $prepared = $preparation->prepare(self::track($path, $key));
            self::assertNotNull($prepared, $key);
            self::assertStringContainsString($mark, (string) file_get_contents($prepared), $key);
        }
        self::assertCount(1, $commands);
        self::assertSame([], glob($this->directory . '/cache/*/*.{pending,part-*,failed}', GLOB_BRACE));
    }

    #[TestWith([5.0, null], 'from the start the file states')]
    #[TestWith([null, 5.0], 'from the origin of its timestamps')]
    #[TestWith([3.0, 5.0], 'from the origin, not the stated start')]
    public function testTheCuesOfAFilmThatStartsLateCountFromItsStart(?float $startTime, ?float $origin): void
    {
        $path = $this->directory . '/film.mkv';
        $moved = ProcessExecutor::exec(['/usr/bin/ffmpeg', '-nostdin', '-loglevel', 'error', '-i', self::QUALIFICATION, '-map', '0', '-c', 'copy', '-output_ts_offset', '5', $path]);
        self::assertSame(0, $moved['code'], $moved['error']);
        $prepared = function (?float $startTime, ?float $origin) use ($path): string {
            $commands = [];
            $preparation = $this->collecting($commands);
            $asset = self::track($path, 's2', startTime: $startTime, origin: $origin);
            self::assertNull($preparation->prepare($asset));
            new SubtitleAssetWorker()->handle($commands[0]->payload);
            $file = (string) $preparation->prepare($asset);
            $cues = (string) file_get_contents($file);
            unlink($file);

            return $cues;
        };

        $whole = $prepared(null, null);
        self::assertStringContainsString('NATIVE MARK 1', $whole);
        self::assertSame($whole, $prepared($startTime, $origin));
    }

    /** @return iterable<string, array{bool, int, list<string>, list<string>}> whether FFmpeg writes cues from the excerpt, its exit code there, its inputs, and the tracks ready before each */
    public static function readings(): iterable
    {
        yield 'from the blocks the index lists, the selected track first' => [true, 0, ['excerpt', 'excerpt'], ['', 's2']];
        yield 'from the whole film when a track comes out empty' => [false, 0, ['excerpt', 'film'], ['', '']];
        yield 'from the whole film when FFmpeg fails after some cues' => [true, 1, ['excerpt', 'film'], ['', '']];
    }

    /**
     * @param list<string> $inputs
     * @param list<string> $ready
     */
    #[DataProvider('readings')]
    public function testAFilmIsReadWholeOnlyWhenItsIndexDoesNotLeadToTheTrack(bool $writes, int $exitCode, array $inputs, array $ready): void
    {
        $commands = [];
        $preparation = $this->collecting($commands);
        $path = $this->directory . '/film.mkv';
        copy(self::QUALIFICATION, $path);
        self::assertNull($preparation->prepare(self::track($path, 's2', startTime: 0.0)));
        $seen = ['inputs' => [], 'ready' => []];
        $client = $this->createStub(NativeExecutionClientInterface::class);
        $client->method('submit')->willReturnCallback(function (array $command) use (&$seen, $path, $writes, $preparation): NativeExecutionHandle {
            $input = $command[array_search('-i', $command, true) + 1];
            $seen['inputs'][] = $input === $path ? 'film' : 'excerpt';
            $keys = array_keys(self::TEXT_STREAMS);
            $seen['ready'][] = implode(' ', array_filter($keys, fn (string $key): bool => $preparation->prepare(self::track($path, $key)) !== null));
            foreach (array_keys($command, '-map', true) as $map) {
                $output = array_find(array_slice($command, $map), static fn (string $argument): bool => str_contains($argument, '.part-'));
                file_put_contents((string) $output, "WEBVTT\n\n" . ($writes || $input === $path ? "00:00.000 --> 00:01.000\n[Script Info]\nDialogue: text\n" : ''));
            }

            return new NativeExecutionHandle(str_repeat('a', 64), 1);
        });
        $client->method('inspect')->willReturnCallback(static function () use (&$seen, $exitCode): array {
            return ['state' => 'exited', 'exitCode' => array_last($seen['inputs']) === 'film' ? 0 : $exitCode, 'stdout' => '', 'stderr' => ''];
        });
        $client->method('release')->willReturn(true);

        ProcessExecutor::configureNativeExecution($client);
        try {
            new SubtitleAssetWorker()->handle($commands[0]->payload);
        } finally {
            ProcessExecutor::configureNativeExecution(null);
        }

        self::assertSame(['inputs' => $inputs, 'ready' => $ready], $seen);
        foreach (array_keys(self::TEXT_STREAMS) as $key) {
            self::assertNotNull($preparation->prepare(self::track($path, $key)), $key);
        }
        self::assertSame([], glob($this->directory . '/cache/*/*.{pending,part-*,input*,failed}', GLOB_BRACE));
    }

    public function testATrackThatTheIndexLeavesOutIsReadWhenItIsSelected(): void
    {
        $commands = [];
        $preparation = $this->collecting($commands);
        $path = $this->directory . '/film.mkv';
        // The index no longer names the track of stream 3.
        file_put_contents($path, str_replace("\xF7\x81\x04", "\xF7\x81\x6F", (string) file_get_contents(self::QUALIFICATION)));
        self::assertNull($preparation->prepare(self::track($path, 's2', startTime: 0.0)));
        new SubtitleAssetWorker()->handle($commands[0]->payload);

        $ready = array_filter(array_keys(self::TEXT_STREAMS), static fn (string $key): bool => $preparation->prepare(self::track($path, $key, startTime: 0.0)) !== null);
        self::assertSame(['s2', 's4', 's5'], array_values($ready));
        self::assertCount(2, $commands);
        new SubtitleAssetWorker()->handle($commands[1]->payload);
        self::assertStringContainsString(',60,&H0000FFFF,', (string) file_get_contents((string) $preparation->prepare(self::track($path, 's3'))));
    }

    public function testATrackThatCannotBeReadCostsTheSelectedOneNothing(): void
    {
        $commands = [];
        $preparation = $this->collecting($commands);
        $path = $this->directory . '/film.mkv';
        copy(self::QUALIFICATION, $path);
        $broken = ['s99' => ['codec' => 'subrip', 'streamIndex' => 99]];

        self::assertNull($preparation->prepare(self::track($path, 's2', $broken)));
        new SubtitleAssetWorker()->handle($commands[0]->payload);

        $prepared = $preparation->prepare(self::track($path, 's2', $broken));
        self::assertNotNull($prepared);
        self::assertStringContainsString('NATIVE MARK 1', (string) file_get_contents($prepared));
        self::assertSame([], glob($this->directory . '/cache/*/*.{pending,part-*,failed}', GLOB_BRACE));
    }

    public function testTheOtherTracksTakeOnlyTheRoomThatIsLeftForTheSource(): void
    {
        $commands = [];
        $preparation = $this->collecting($commands);
        $streams = array_combine(
            array_map(static fn (int $index): string => 's' . $index, range(2, 41)),
            array_map(static fn (int $index): array => ['codec' => 'subrip', 'streamIndex' => $index], range(2, 41)),
        );
        $track = new VideoSubtitleAsset($this->asset()->source, 's2', 'subrip', 'embedded', 'revision', 2, textStreams: $streams);

        self::assertNull($preparation->prepare($track));

        $payload = json_decode($commands[0]->payload, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(range(3, 17), array_column($payload['alongside'], 'streamIndex'), 'A source may hold 256 MB, and each track may take 16.');
        self::assertCount(16, glob($this->directory . '/cache/*/*.pending') ?: []);
    }

    public function testTheTracksOfOneReadingCountAsOnePreparation(): void
    {
        $commands = [];
        $preparation = $this->collecting($commands);
        $path = $this->directory . '/film.mkv';
        copy(self::QUALIFICATION, $path);
        $script = self::track($path, 's3');

        self::assertNull($preparation->prepare($script));
        self::assertCount(4, glob($this->directory . '/cache/*/*.pending') ?: []);
        self::assertNull($preparation->prepare(new VideoSubtitleAsset($script->source, 'f8', 'ttf', 'font', 'revision', 8)));

        self::assertCount(2, $commands, 'The font of a script is prepared beside it.');
    }

    /** @return iterable<string, array{int, int}> a source's bytes and the seconds its extraction may take */
    public static function timeLimits(): iterable
    {
        yield 'an episode' => [700_000_000, 120];
        yield 'a film copied from a Blu-ray' => [28_000_000_000, 2800];
        yield 'a film no hour is enough for' => [90_000_000_000, 3000];
    }

    #[DataProvider('timeLimits')]
    public function testAnExtractionMayTakeAsLongAsASlowDiskReadsItsSource(int $bytes, int $seconds): void
    {
        self::sparseFile($this->directory . '/source', $bytes);
        $handle = new NativeExecutionHandle(str_repeat('a', 64), 1);
        $client = $this->createMock(NativeExecutionClientInterface::class);
        $client->expects(self::once())->method('submit')->with(self::anything(), (float) $seconds)->willReturn($handle);
        $client->method('inspect')->willReturn(['state' => 'exited', 'exitCode' => -1, 'stdout' => '', 'stderr' => '', 'error' => 'Native execution deadline exceeded.']);
        $client->method('release')->willReturn(true);
        $output = $this->directory . '/result.vtt';
        ProcessExecutor::configureNativeExecution($client);
        try {
            new SubtitleAssetWorker()->handle(json_encode([
                'source' => $this->directory . '/source',
                'sourceIdentity' => SubtitleAssetPreparation::fingerprint($this->directory . '/source'),
                'output' => $output,
                'format' => 'vtt', 'codec' => 'subrip', 'sidecar' => false, 'streamIndex' => 2, 'origin' => null,
            ], JSON_THROW_ON_ERROR));
            self::fail('An extraction that ran out of time was accepted.');
        } catch (UnrecoverableMessageHandlingException) {
            self::assertFileExists($output . '.failed');
        } finally {
            ProcessExecutor::configureNativeExecution(null);
        }
    }

    public function testSidecarBytesReadAfterResolutionMustMatchTheAuthorizedDigest(): void
    {
        $base = $this->asset();
        $asset = new VideoSubtitleAsset(
            $base->source,
            $base->key,
            'webvtt',
            'sidecar',
            'authorized-A',
            libraryId: $base->libraryId,
            relativePath: $base->relativePath,
            resolvedPath: $base->resolvedPath,
            sourceFingerprint: SubtitleAssetPreparation::fingerprint($base->source->filePath),
            sidecarContentDigest: hash('xxh3', "WEBVTT\n\nA\n"),
        );
        $files = $this->createStub(LibraryMediaFilesInterface::class);
        $files->method('readSidecar')->willReturn("WEBVTT\n\nB\n");
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');
        $preparation = new SubtitleAssetPreparation($bus, $files, $this->directory . '/cache');
        try {
            $preparation->prepare($asset);
            self::fail('Replaced sidecar bytes were accepted under the old grant.');
        } catch (\RuntimeException) {
            self::assertSame([], glob($this->directory . '/cache/*/*.input-*'));
            self::assertSame([], glob($this->directory . '/cache/*/*.pending'));
            self::assertSame([], glob($this->directory . '/cache/*/*.vtt'));
        }
    }

    public function testReplacedVideoCannotFillTheAuthorizedAssetCache(): void
    {
        $base = $this->asset();
        $asset = new VideoSubtitleAsset(
            $base->source,
            's2',
            'subrip',
            'embedded',
            'authorized-A',
            2,
            sourceFingerprint: SubtitleAssetPreparation::fingerprint($base->source->filePath),
        );
        file_put_contents($base->source->filePath, 'replacement-video');
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');
        $preparation = new SubtitleAssetPreparation($bus, $this->createStub(LibraryMediaFilesInterface::class), $this->directory . '/cache');
        $this->expectException(\RuntimeException::class);
        $preparation->prepare($asset);
    }

    public function testVideoReplacementAfterSidecarStagingPreventsPublication(): void
    {
        $command = null;
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')->willReturnCallback(static function (object $message) use (&$command): Envelope {
            $command = $message;
            return new Envelope($message);
        });
        $files = $this->createStub(LibraryMediaFilesInterface::class);
        $files->method('readSidecar')->willReturn("WEBVTT\n\n");
        $asset = $this->asset();
        $preparation = new SubtitleAssetPreparation($bus, $files, $this->directory . '/cache');
        $preparation->prepare($asset);
        file_put_contents($asset->source->filePath, 'replacement-video');
        try {
            new SubtitleAssetWorker()->handle($command->payload);
            self::fail('A sidecar was published for a replaced video.');
        } catch (\RuntimeException) {
            self::assertSame([], glob($this->directory . '/cache/*/*.input-*'));
            self::assertSame([], glob($this->directory . '/cache/*/*.vtt'));
            self::assertSame([], glob($this->directory . '/cache/*/*.pending'));
        }
    }

    public function testDispatchFailureRemovesStagedInputsAndThePendingMarker(): void
    {
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')->willThrowException(new \RuntimeException('Queue unavailable.'));
        $files = $this->createStub(LibraryMediaFilesInterface::class);
        $files->method('readSidecar')->willReturn("WEBVTT\n\n");
        $preparation = new SubtitleAssetPreparation($bus, $files, $this->directory . '/cache');
        try {
            $preparation->prepare($this->asset());
            self::fail('Queue failure was ignored.');
        } catch (\RuntimeException) {
            self::assertSame([], glob($this->directory . '/cache/*/*.input-*'));
            self::assertSame([], glob($this->directory . '/cache/*/*.pending'));
        }
    }

    public function testLateAttemptCannotRemoveItsReplacementLeaseOrInput(): void
    {
        $commands = [];
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::exactly(2))->method('dispatch')->willReturnCallback(static function (object $message) use (&$commands): Envelope {
            $commands[] = $message;
            return new Envelope($message);
        });
        $files = $this->createStub(LibraryMediaFilesInterface::class);
        $files->method('readSidecar')->willReturn("WEBVTT\n\n");
        $preparation = new SubtitleAssetPreparation($bus, $files, $this->directory . '/cache');
        $asset = $this->asset();
        $preparation->prepare($asset);
        $old = json_decode($commands[0]->payload, true, flags: JSON_THROW_ON_ERROR);
        touch($old['output'] . '.pending', time() - 151);
        clearstatcache();
        $preparation->prepare($asset);
        $current = json_decode($commands[1]->payload, true, flags: JSON_THROW_ON_ERROR);
        self::assertNotSame($old['source'], $current['source']);
        new SubtitleAssetWorker()->handle($commands[0]->payload);
        self::assertSame($current['leaseToken'], file_get_contents($current['output'] . '.pending'));
        self::assertFileExists($current['source']);
        new SubtitleAssetWorker()->handle($commands[1]->payload);
        self::assertFileDoesNotExist($current['output'] . '.pending');
        self::assertFileDoesNotExist($current['source']);
    }

    public function testColdOriginalMp4PreparesMovTextWithoutAVideoProducer(): void
    {
        $path = dirname(__DIR__, 4) . '/Fixtures/Transcode/Subtitles/media/qualification.mp4';
        $source = new VideoSourceMetadata(
            new Uuid(),
            '123456789012345678901',
            $path,
            'qualification.mp4',
            filesize($path),
            'video/mp4',
            hash_file('xxh3', $path),
            'mov',
            'h264',
            0,
            [],
            640,
            360,
            24.0,
            8.0,
        );
        $asset = new VideoSubtitleAsset(
            $source,
            's2',
            'mov_text',
            'embedded',
            'mp4-revision',
            2,
            sourceFingerprint: SubtitleAssetPreparation::fingerprint($path),
        );
        $command = null;
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')->willReturnCallback(static function (object $message) use (&$command): Envelope {
            $command = $message;
            return new Envelope($message);
        });
        $preparation = new SubtitleAssetPreparation($bus, $this->createStub(LibraryMediaFilesInterface::class), $this->directory . '/cache');
        self::assertNull($preparation->prepare($asset));
        self::assertInstanceOf(PrepareSubtitleAsset::class, $command);
        new SubtitleAssetWorker()->handle($command->payload);
        $result = $preparation->prepare($asset);
        self::assertNotNull($result);
        $contents = file_get_contents($result);
        self::assertStringContainsString('NATIVE MARK 1', $contents);
        self::assertStringContainsString('00:01.000 --> 00:03.000', $contents);
        self::assertStringContainsString('NATIVE MARK 2', $contents);
        self::assertStringContainsString('00:05.000 --> 00:07.000', $contents);
    }

    public function testNestedSidecarUsesResolvedPathThroughTheActualLibraryReader(): void
    {
        $root = $this->directory . '/library';
        mkdir($root . '/Nested', 0700, true);
        $path = $root . '/Nested/movie.en.vtt';
        $contents = "WEBVTT\n\n00:01.000 --> 00:03.000\nLibrary cue\n";
        file_put_contents($path, $contents);
        $base = $this->asset();
        $asset = new VideoSubtitleAsset(
            $base->source,
            $base->key,
            'webvtt',
            'sidecar',
            'library-revision',
            libraryId: $base->libraryId,
            relativePath: 'Nested/movie.en.vtt',
            sidecarContentDigest: hash('xxh3', $contents),
            resolvedPath: $path,
        );
        $command = null;
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')->willReturnCallback(static function (object $message) use (&$command): Envelope {
            $command = $message;
            return new Envelope($message);
        });
        $preparation = new SubtitleAssetPreparation($bus, $this->actualLibraryFiles($root), $this->directory . '/cache');
        self::assertNull($preparation->prepare($asset));
        self::assertInstanceOf(PrepareSubtitleAsset::class, $command);
        new SubtitleAssetWorker()->handle($command->payload);
        $result = $preparation->prepare($asset);
        self::assertNotNull($result);
        self::assertSame($contents, file_get_contents($result));
    }

    /** @return iterable<string, array{string}> */
    public static function escapingSidecars(): iterable
    {
        yield 'parent escape' => ['parent'];
        yield 'symlink escape' => ['symlink'];
    }

    #[DataProvider('escapingSidecars')]
    public function testResolvedSidecarStillCannotEscapeTheLibraryBoundary(string $kind): void
    {
        $root = $this->directory . '/library';
        mkdir($root, 0700);
        $outside = $this->directory . '/outside.vtt';
        file_put_contents($outside, "WEBVTT\n\n");
        $path = $root . '/../outside.vtt';
        if ($kind === 'symlink') {
            $path = $root . '/movie.en.vtt';
            symlink($outside, $path);
        }
        $base = $this->asset();
        $asset = new VideoSubtitleAsset(
            $base->source,
            $base->key,
            'webvtt',
            'sidecar',
            'library-revision',
            libraryId: $base->libraryId,
            relativePath: 'movie.en.vtt',
            resolvedPath: $path,
        );
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');
        $preparation = new SubtitleAssetPreparation($bus, $this->actualLibraryFiles($root), $this->directory . '/cache');
        try {
            $preparation->prepare($asset);
            self::fail('An outside sidecar crossed the library boundary.');
        } catch (\RuntimeException) {
            self::assertSame([], glob($this->directory . '/cache/*/*.input-*'));
            self::assertSame([], glob($this->directory . '/cache/*/*.pending'));
        }
    }

    public function testADiscTitleSubtitleIsNeverExtractedFromTheBackup(): void
    {
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');
        mkdir($this->directory . '/VIDEO_TS');
        $source = new VideoSourceMetadata(new Uuid(), '123456789012345678901', $this->directory . '/VIDEO_TS', 'VIDEO_TS', 0,
            'application/octet-stream', str_repeat('a', 32), 'dvdvideo', 'mpeg2video', 0, [], 720, 480, 29.97, 5400.0,
            discTitle: new DiscTitle(DiscFormat::Dvd, 1));
        $preparation = new SubtitleAssetPreparation($bus, $this->createStub(LibraryMediaFilesInterface::class), $this->directory . '/cache');

        $this->expectExceptionObject(new \RuntimeException('A disc title has no subtitle to prepare.'));
        $preparation->prepare(new VideoSubtitleAsset($source, 's3', 'dvd_subtitle', 'embedded', 'revision', 3));
    }

    private function actualLibraryFiles(string $root): LibraryMediaFiles
    {
        $libraries = $this->createStub(LibraryRepositoryInterface::class);
        $libraries->method('findByUuid')->willReturn(Library::create(
            'Subtitle library',
            new LibrarySlug('subtitle-library'),
            new LibraryPath($root),
            LibraryType::Movie,
            FilesystemType::Local,
        ));
        return new LibraryMediaFiles(
            $libraries,
            $this->createStub(LibraryFileIndexRepositoryInterface::class),
            new MediaFileGuard(),
            $this->createStub(EntityManagerInterface::class),
            new MockClock(),
            new NullLogger(),
        );
    }

    /** The file beside the video, as the inventory resolves it. */
    private function listed(string $videoPath, string $sidecarPath): VideoSubtitleAsset
    {
        $video = Video::create($videoPath, 'source-hash');
        $source = new VideoSourceMetadata(
            $video->getId(), (string) $video->getPublicId(), $videoPath, 'Movie.mkv', 5, 'video/matroska', 'source-hash',
            'matroska', 'h264', 0, [], 16, 16, 24.0, 10.0, libraryId: new Uuid(), indexedPath: $videoPath,
        );
        $videos = $this->createStub(VideoPortInterface::class);
        $videos->method('getSourceMetadata')->willReturn($source);
        $videos->method('findByPublicId')->willReturn($video);
        $sidecars = $this->createStub(VideoSidecarIndexInterface::class);
        $sidecars->method('subtitlesForVideo')->willReturn([['path' => $sidecarPath, 'relativePath' => basename($sidecarPath), 'hash' => 'indexed']]);
        $resolver = $this->createStub(LibraryMediaFileResolverInterface::class);
        $resolver->method('resolve')->willReturn($sidecarPath);
        $inventory = new VideoSubtitleInventory($videos, $sidecars, $resolver, new SidecarName());
        $scope = LibraryReadScope::unrestricted();
        $key = $inventory->tracks($video->getPublicId(), $scope)[0]['key'] ?? '';
        $asset = $inventory->resolve($video->getPublicId(), $scope, $key);
        self::assertNotNull($asset);

        return $asset;
    }

    /** @param list<PrepareSubtitleAsset> $commands receives what the preparation dispatches */
    private function collecting(array &$commands): SubtitleAssetPreparation
    {
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (object $message) use (&$commands): Envelope {
            $commands[] = $message;

            return new Envelope($message);
        });

        return new SubtitleAssetPreparation($bus, $this->createStub(LibraryMediaFilesInterface::class), $this->directory . '/cache');
    }

    /** @param array<string, array{codec: string, streamIndex: int}> $more */
    private static function track(string $path, string $key, array $more = [], ?float $startTime = null, ?float $origin = null): VideoSubtitleAsset
    {
        static $id = new Uuid();
        $source = new VideoSourceMetadata($id, '123456789012345678901', $path, 'film.mkv', 5, 'video/matroska', 'hash', 'matroska', 'h264', 0, [], 640, 360, 24.0, 8.0, $startTime, sourceTimestampOrigin: $origin);
        $streams = [...self::TEXT_STREAMS, ...$more];

        return new VideoSubtitleAsset($source, $key, $streams[$key]['codec'], 'embedded', 'revision', $streams[$key]['streamIndex'], textStreams: $streams);
    }

    private static function embedded(VideoSourceMetadata $source): VideoSubtitleAsset
    {
        return new VideoSubtitleAsset($source, 's2', 'subrip', 'embedded', 'revision', 2);
    }

    /** A file of this length that takes no space. */
    private static function sparseFile(string $path, int $bytes): void
    {
        $file = fopen($path, 'c');
        self::assertIsResource($file);
        self::assertTrue(ftruncate($file, $bytes));
        fclose($file);
    }

    private function asset(string $revision = 'revision'): VideoSubtitleAsset
    {
        $source = new VideoSourceMetadata(
            new Uuid(),
            '123456789012345678901',
            $this->directory . '/source',
            'source.mkv',
            6,
            'video/matroska',
            'hash',
            'matroska',
            'h264',
            0,
            [],
            16,
            16,
            24.0,
            10.0,
        );
        // Keep the same source identity across calls.
        static $videoId;
        $videoId ??= new Uuid();
        $source = new VideoSourceMetadata(
            $videoId,
            $source->publicId,
            $source->filePath,
            $source->filename,
            $source->size,
            $source->mimeType,
            $source->hash,
            $source->containerFormat,
            $source->videoCodec,
            $source->videoStreamIndex,
            [],
            16,
            16,
            24.0,
            10.0,
        );
        return new VideoSubtitleAsset(
            $source,
            'x' . str_repeat('a', 32),
            'webvtt',
            'sidecar',
            $revision,
            libraryId: new Uuid(),
            relativePath: 'movie.en.vtt',
            resolvedPath: $this->directory . '/movie.en.vtt',
        );
    }
}
