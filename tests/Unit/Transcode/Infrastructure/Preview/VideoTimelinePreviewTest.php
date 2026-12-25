<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\Preview;

use App\Catalog\Application\Dto\VideoSourceMetadata;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\DiscFormat;
use App\Shared\Domain\ValueObject\DiscTitle;
use App\Transcode\Application\Command\PrepareTimelinePreview;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use App\Transcode\Infrastructure\Messaging\TimelinePreviewMessagePayloadCodec;
use App\Transcode\Infrastructure\Preview\VideoTimelinePreview;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

final class VideoTimelinePreviewTest extends TestCase
{
    private string $directory;
    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-preview-' . (random_bytes(6) |> bin2hex(...));
        mkdir($this->directory);
        file_put_contents($this->directory . '/source', 'source');
    }
    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory);
    }
    private function source(string $hash = 'hash', ?float $duration = 120.0, ?DiscTitle $discTitle = null): VideoSourceMetadata
    {
        return new VideoSourceMetadata(
            new Uuid(),
            '123456789012345678901',
            $this->directory . '/source',
            'source',
            6,
            'video/mp4',
            $hash,
            'mp4',
            'h264',
            2,
            [],
            1920,
            1080,
            24.0,
            $duration,
            discTitle: $discTitle,
        );
    }
    public function testADiscTitleHasNoTimelinePreviewAndQueuesNoPreparation(): void
    {
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');
        $previews = new VideoTimelinePreview($bus, $this->directory);
        $title = $this->source(discTitle: new DiscTitle(DiscFormat::Dvd, 1));

        $description = $previews->describe($title);

        self::assertSame('unavailable', $description['state']);
        self::assertNull($description['url']);
        self::assertSame(0, $description['count']);
        file_put_contents($this->directory . '/' . VideoTimelinePreview::cacheIdentity($title) . '.jpg', 'image');
        self::assertNull($previews->image($title));
        self::assertSame([], glob($this->directory . '/*.pending') ?: []);
    }

    public function testRemovingACachedSourceDeletesItsFilesUnderTheCurrentNameAndRefusesAnotherLength(): void
    {
        $source = $this->source();
        $identity = VideoTimelinePreview::cacheIdentity($source);
        self::assertMatchesRegularExpression('/\A[a-f0-9]{32}\z/D', $identity);
        $other = str_repeat('c', 32);
        $oldLength = str_repeat('b', 64);
        foreach ([$identity, $other, $oldLength] as $name) {
            file_put_contents($this->directory . '/' . $name . '.jpg', 'image');
        }

        VideoTimelinePreview::removeCachedSource($this->directory, $identity);
        self::assertFileDoesNotExist($this->directory . '/' . $identity . '.jpg');
        self::assertFileExists($this->directory . '/' . $other . '.jpg');

        VideoTimelinePreview::removeCachedSource($this->directory, $oldLength);
        self::assertFileExists($this->directory . '/' . $oldLength . '.jpg');
        self::assertFileDoesNotExist($this->directory . '/' . $oldLength . '.cancelled');
    }
    public function testRequestsShareOneQueuedPreparationAndNeverExposePartialFiles(): void
    {
        $command = null;
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')->willReturnCallback(static function (object $message) use (&$command): Envelope {
            $command = $message;
            return new Envelope($message);
        });
        $previews = new VideoTimelinePreview($bus, $this->directory);
        self::assertSame('pending', $previews->describe($this->source())['state']);
        self::assertInstanceOf(PrepareTimelinePreview::class, $command);
        self::assertSame('pending', $previews->describe($this->source())['state']);
        file_put_contents($this->directory . '/' . $command->identity . '.part', 'partial');
        self::assertNull($previews->image($this->source()));
        file_put_contents($this->directory . '/' . $command->identity . '.jpg', 'complete');
        self::assertSame('ready', $previews->describe($this->source())['state']);
        self::assertNotNull($previews->image($this->source()));
        self::assertNull($previews->image($this->source('changed')));
        file_put_contents($this->directory . '/source', 'changed-source-size');
        self::assertNull($previews->image($this->source()));
    }
    public function testExpiredQueueClaimsDoNotPreventPreparation(): void
    {
        for ($index = 0; $index < 256; ++$index) {
            touch($this->directory . '/' . $index . '.pending', time() - 601);
        }
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())
            ->method('dispatch')
            ->willReturnCallback(static fn(object $message): Envelope => new Envelope($message));
        $previews = new VideoTimelinePreview($bus, $this->directory);

        self::assertSame('pending', $previews->describe($this->source())['state']);
        self::assertCount(1, glob($this->directory . '/*.pending'));
    }

    public function testFullQueuePreservesAnExistingClaimAndRejectsNewWork(): void
    {
        $source = $this->source();
        touch($this->directory . '/' . VideoTimelinePreview::cacheIdentity($source) . '.pending');
        for ($index = 0; $index < 255; ++$index) {
            touch($this->directory . '/' . $index . '.pending');
        }
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');
        $previews = new VideoTimelinePreview($bus, $this->directory);

        self::assertSame('pending', $previews->describe($source)['state']);
        self::assertSame('unavailable', $previews->describe($this->source('new'))['state']);
        self::assertCount(256, glob($this->directory . '/*.pending'));
    }

    public function testUnknownDurationDoesNotQueueAndDispatchFailureKeepsMetadataUsable(): void
    {
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')->willThrowException(new \RuntimeException('queue unavailable'));
        $previews = new VideoTimelinePreview($bus, $this->directory);
        self::assertSame('unavailable', $previews->describe($this->source(duration: null))['state']);
        self::assertSame('failed', $previews->describe($this->source())['state']);
        self::assertSame([], glob($this->directory . '/*.pending'), 'The next request may queue it again.');
        self::assertNull($previews->image($this->source()));
    }
    public function testActualFramesPublishOneBoundedContactSheet(): void
    {
        if (!is_executable('/usr/bin/ffmpeg')) {
            self::markTestSkipped('FFmpeg is required for actual frame generation.');
        }
        $path = $this->directory . '/movie.mp4';
        $result = ProcessExecutor::exec([
            '/usr/bin/ffmpeg', '-v', 'error', '-y', '-f', 'lavfi', '-i', 'color=c=red:s=320x180:r=2:d=2',
            '-c:v', 'mpeg4', $path,
        ], 10);
        self::assertSame(0, $result['code'], $result['error']);
        $source = new VideoSourceMetadata(
            new Uuid(),
            '123456789012345678901',
            $path,
            'movie.mp4',
            1,
            'video/mp4',
            'hash',
            'mp4',
            'mpeg4',
            0,
            [],
            320,
            180,
            2.0,
            2.0,
        );
        $command = null;
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')->willReturnCallback(static function (object $message) use (&$command): Envelope {
            $command = $message;
            return new Envelope($message);
        });
        $previews = new VideoTimelinePreview($bus, $this->directory);
        self::assertSame('pending', $previews->describe($source)['state']);
        $previews->prepare($command);
        $image = $previews->image($source);
        self::assertNotNull($image);
        self::assertSame('ready', $previews->describe($source)['state']);
        $dimensions = getimagesize($image);
        self::assertSame(1600, $dimensions[0]);
        self::assertSame(90, $dimensions[1]);
        self::assertLessThan(4_000_000, filesize($image));
        $codec = new TimelinePreviewMessagePayloadCodec();
        $fields = $codec->fields('transcode.prepare_timeline_preview');
        $restored = $codec->decode(
            'transcode.prepare_timeline_preview',
            array_combine(
                $fields,
                $codec->encode($command),
            ),
        );
        self::assertEquals($command, $restored);
        VideoTimelinePreview::removeCachedSource($this->directory, VideoTimelinePreview::cacheIdentity($source));
        self::assertNull($previews->image($source));
        $previews->prepare($restored);
        self::assertNull($previews->image($source));
        self::assertSame('unavailable', $previews->describe($source)['state']);
    }

    public function testASheetThatOutlastsItsTurnIsQueuedAgainUntilItIsFinished(): void
    {
        $path = $this->directory . '/movie.mp4';
        $result = ProcessExecutor::exec([
            '/usr/bin/ffmpeg', '-v', 'error', '-y', '-f', 'lavfi', '-i', 'color=c=red:s=320x180:r=2:d=25', '-c:v', 'mpeg4', $path,
        ], 10);
        self::assertSame(0, $result['code'], $result['error']);
        $source = new VideoSourceMetadata(new Uuid(), '123456789012345678901', $path, 'movie.mp4', 1, 'video/mp4', 'hash', 'mp4', 'mpeg4', 0, [], 320, 180, 2.0, 25.0);
        $queued = [];
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message) use (&$queued): Envelope {
            $lock = fopen($this->directory . '/' . $message->identity . '.lock', 'c');
            self::assertTrue(flock($lock, LOCK_EX | LOCK_NB), 'A consumer that takes the message at once finds the lock free.');
            $queued[] = $message;

            return new Envelope($message);
        });
        $previews = new VideoTimelinePreview($bus, $this->directory, turnSeconds: 0);

        $states = [$previews->describe($source)['state']];
        touch($this->directory . '/' . $queued[0]->identity . '.failed');
        for ($turn = 0; isset($queued[$turn]) && $turn < 5; $turn++) {
            $previews->prepare($queued[$turn]);
            $states[] = $previews->describe($source)['state'];
        }

        self::assertSame(['pending', 'pending', 'pending', 'ready'], $states);
        self::assertEquals([$queued[0], $queued[0], $queued[0]], $queued);
        self::assertSame([], glob($this->directory . '/*.{jpeg,part,pending,failed}', GLOB_BRACE));
    }

    public function testThePicturesOfAnUnfinishedSheetGoTogetherADayAfterTheLastWorkOnIt(): void
    {
        $old = time() - 86401;
        foreach (['recent' => time(), 'left' => $old] as $sheet => $worked) {
            touch($this->directory . "/{$sheet}.000.jpeg", $old);
            touch($this->directory . "/{$sheet}.001.jpeg", $worked);
            touch($this->directory . "/{$sheet}.lock", $worked);
        }

        new VideoTimelinePreview($this->createStub(MessageBusInterface::class), $this->directory)->describe($this->source());

        self::assertCount(2, glob($this->directory . '/recent.*.jpeg'));
        self::assertSame([], glob($this->directory . '/left.*'));
    }

    public function testAManifestNamedLikeAFilmGetsNoContactSheetOfTheFilmItNames(): void
    {
        $film = $this->directory . '/elsewhere.mp4';
        $result = ProcessExecutor::exec([
            '/usr/bin/ffmpeg', '-v', 'error', '-y', '-f', 'lavfi', '-i', 'color=c=red:s=320x180:r=2:d=2',
            '-c:v', 'libx264', '-pix_fmt', 'yuv420p', $film,
        ], 10);
        self::assertSame(0, $result['code'], $result['error']);
        $manifest = $this->directory . '/Holiday Clip (2021).mkv';
        file_put_contents($manifest, '<?xml version="1.0" encoding="utf-8"?><MPD xmlns="urn:mpeg:dash:schema:mpd:2011"'
            . ' profiles="urn:mpeg:dash:profile:isoff-on-demand:2011" type="static" mediaPresentationDuration="PT2S" minBufferTime="PT1S">'
            . '<Period><AdaptationSet mimeType="video/mp4"><Representation id="1" bandwidth="100000" codecs="avc1.64000d">'
            . '<BaseURL>' . $film . '</BaseURL><SegmentBase indexRange="0-0"/></Representation></AdaptationSet></Period></MPD>');
        $source = new VideoSourceMetadata(new Uuid(), '123456789012345678902', $manifest, 'Holiday Clip (2021).mkv', 1,
            'video/x-matroska', 'hash', 'matroska', 'h264', 0, [], 320, 180, 2.0, 2.0);
        $command = null;
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')->willReturnCallback(static function (object $message) use (&$command): Envelope {
            $command = $message;
            return new Envelope($message);
        });
        $previews = new VideoTimelinePreview($bus, $this->directory);
        $previews->describe($source);

        try {
            $previews->prepare($command);
            self::fail('A manifest must not yield a contact sheet.');
        } catch (\RuntimeException) {
            self::assertNull($previews->image($source));
        }
    }

    public function testGenerationFailureIsRecordedAndNeverPublished(): void
    {
        $command = null;
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')->willReturnCallback(static function (object $message) use (&$command): Envelope {
            $command = $message;
            return new Envelope($message);
        });
        $previews = new VideoTimelinePreview($bus, $this->directory);
        $previews->describe($this->source());
        try {
            $previews->prepare($command);
            self::fail('Invalid media must fail generation.');
        } catch (\RuntimeException) {
            self::assertSame('failed', $previews->describe($this->source())['state']);
            self::assertNull($previews->image($this->source()));
        }
    }
}
