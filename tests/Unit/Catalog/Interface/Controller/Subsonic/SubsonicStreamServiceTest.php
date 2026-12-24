<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Interface\Controller\Subsonic;

use App\Catalog\Interface\Controller\Subsonic\SubsonicError;
use App\Catalog\Interface\Controller\Subsonic\SubsonicStreamService;
use App\Media\Application\Port\StreamPortInterface;
use App\Media\Domain\Model\TrackStreamMetadata;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Transcode\Application\Port\AudioRendition;
use App\Transcode\Application\Port\AudioRenditionFormat;
use App\Transcode\Application\Port\AudioRenditionPortInterface;
use App\Transcode\Application\Port\MediaExecutionPolicyInterface;
use App\Transcode\Application\Settings\TranscodeSettingDefinitions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SubsonicStreamServiceTest extends TestCase
{
    /** @return iterable<string, array{string, string, ?int, ?string, ?int, ?string}> media type, codec and bitrate of the file, the format and bitrate asked for, and the encode */
    public static function requests(): iterable
    {
        yield 'nothing asked for' => ['audio/flac', 'flac', 900_000, null, null, null];
        yield 'the original asked for' => ['audio/flac', 'flac', 900_000, 'raw', 128, null];
        yield 'a limit the file keeps to' => ['audio/mpeg', 'mp3', 320_000, null, 320, null];
        yield 'a limit the file exceeds' => ['audio/mpeg', 'mp3', 320_000, null, 192, 'mp3 192000'];
        yield 'a limit and a file of unknown bitrate' => ['audio/mpeg', 'mp3', null, null, 320, 'mp3 256000'];
        yield 'the format the file has' => ['audio/mpeg', 'mp3', 320_000, 'MP3', null, null];
        yield 'the format the file has, with less data' => ['audio/mpeg', 'mp3', 320_000, 'mp3', 128, 'mp3 128000'];
        yield 'another format' => ['audio/mpeg', 'mp3', 128_000, 'opus', 320, 'opus 256000'];
        yield 'a lossless format the file has' => ['audio/flac', 'flac', 900_000, 'flac', null, null];
        yield 'a format no file is encoded to' => ['audio/mpeg', 'mp3', 320_000, 'flac', null, null];
        yield 'a format no file is encoded to, with less data' => ['audio/flac', 'flac', 900_000, 'flac', 192, 'mp3 192000'];
        yield 'a codec in another container' => ['audio/mp4', 'aac', 128_000, 'aac', null, 'aac 256000'];
        yield 'another codec in the same container' => ['audio/ogg', 'vorbis', 128_000, 'opus', null, 'opus 256000'];
    }

    #[DataProvider('requests')]
    public function testAFileIsEncodedOnlyWhenItIsNotWhatTheClientAskedFor(
        string $mimeType,
        string $codec,
        ?int $bitrate,
        ?string $format,
        ?int $maxBitRate,
        ?string $encode,
    ): void {
        $streams = $this->createStub(StreamPortInterface::class);
        $streams->method('resolveTrackPath')->willReturn(__FILE__);
        $streams->method('getTrackMetadata')->willReturn(
            new TrackStreamMetadata('song', 'song', __FILE__, $mimeType, 1, $codec, $bitrate, 44_100, 2, 180.0),
        );
        $settings = $this->createStub(SystemSettingsPortInterface::class);
        $settings->method('get')->willReturnMap([[TranscodeSettingDefinitions::MAX_BITRATE, 256], [TranscodeSettingDefinitions::ENABLED, true]]);
        $encoded = null;
        $renditions = $this->createStub(AudioRenditionPortInterface::class);
        $renditions->method('open')->willReturnCallback(
            static function (string $track, string $path, AudioRenditionFormat $format, int $bitrate) use (&$encoded): AudioRendition {
                $encoded = $format->value . ' ' . $bitrate;

                return AudioRendition::complete($format, $path);
            },
        );
        $service = new SubsonicStreamService($streams, $renditions, $this->createStub(MediaExecutionPolicyInterface::class), $settings);

        $response = $service->deliver(new PublicId(), $format, $maxBitRate);

        self::assertSame($encode, $encoded);
        if ($encode === null) {
            self::assertSame($mimeType, $response->headers->get('Content-Type'));
        }
    }

    public function testADownloadIsTheFileWhateverTheClientPlaysAndAFileThatIsGoneIsNotFound(): void
    {
        $renditions = $this->createMock(AudioRenditionPortInterface::class);
        $renditions->expects($this->never())->method('open');
        $streams = $this->createStub(StreamPortInterface::class);
        $streams->method('resolveTrackPath')->willReturnOnConsecutiveCalls(__FILE__, __DIR__ . '/gone.flac');
        $streams->method('getTrackMetadata')->willReturn(
            new TrackStreamMetadata('song', 'song', __FILE__, 'audio/flac', 1, 'flac', 900_000, 44_100, 2, 180.0),
        );
        $service = new SubsonicStreamService(
            $streams,
            $renditions,
            $this->createStub(MediaExecutionPolicyInterface::class),
            $this->createStub(SystemSettingsPortInterface::class),
        );

        self::assertSame('audio/flac', $service->deliver(new PublicId(), 'mp3', 128, download: true)->headers->get('Content-Type'));
        $this->expectExceptionObject(SubsonicError::notFound());
        $service->deliver(new PublicId(), null, null);
    }
}
