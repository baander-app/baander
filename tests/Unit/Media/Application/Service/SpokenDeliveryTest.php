<?php

declare(strict_types=1);

namespace App\Tests\Unit\Media\Application\Service;

use App\Media\Application\DTO\DeliveryDecision;
use App\Media\Application\DTO\DeliveryDestination;
use App\Media\Application\DTO\DeliveryKind;
use App\Media\Application\DTO\SpokenFile;
use App\Media\Application\DTO\SpokenSource;
use App\Media\Application\Port\Mp3PlacesInterface;
use App\Media\Application\Port\SpokenSourcePortInterface;
use App\Media\Application\Service\DeliveryCompatibility;
use App\Media\Application\Service\SpokenConversion;
use App\Media\Application\Service\SpokenDelivery;
use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\MediaContainer;
use App\Transcode\Application\Exception\AudioRenditionBusyException;
use App\Transcode\Application\Exception\AudioRenditionFailedException;
use App\Transcode\Application\Port\AudioRendition;
use App\Transcode\Application\Port\AudioRenditionFormat;
use App\Transcode\Application\Port\AudioRenditionPortInterface;
use App\Transcode\Application\Service\MediaExecutionPolicy;
use App\Transcode\Application\Settings\TranscodeSettingDefinitions;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class SpokenDeliveryTest extends TestCase
{
    private const string HASH = '0123456789abcdef';

    private Uuid $owner;
    private PublicId $file;

    protected function setUp(): void
    {
        $this->owner = new Uuid();
        $this->file = new PublicId();
    }

    #[TestWith([MediaContainer::Mpeg4Audio, 'aac'])]
    #[TestWith([MediaContainer::Mpeg4Audio, 'mp3'])]
    #[TestWith([MediaContainer::Opus, 'opus'])]
    #[TestWith([MediaContainer::Flac, 'flac'])]
    public function testAFileThatTheDestinationPlaysExactlyIsDeliveredAsItIs(MediaContainer $container, string $codec): void
    {
        $decision = $this->decide($this->source($container, $codec), places: $this->unasked());

        self::assertSame(DeliveryKind::Original, $decision->kind);
        self::assertSame($this->url(), $decision->url);
    }

    public function testAnMp3FileWithExactPlacesIsDeliveredAsItIs(): void
    {
        self::assertSame([DeliveryKind::Original, $this->url()], $this->answer($this->decide($this->source())));
    }

    public function testAnMp3FileWithoutExactPlacesIsCopiedIntoMp4(): void
    {
        $audio = $this->createMock(AudioRenditionPortInterface::class);
        $audio->expects(self::exactly(2))->method('prepareCopy')
            ->with($this->file->toString(), '/books/part 1.mp3', self::HASH, 0, AudioRenditionFormat::Mp3)
            ->willReturn(null, AudioRendition::complete(AudioRenditionFormat::Mp3, '/copy.m4a', 'audio/mp4'));

        $first = $this->decide($this->source(), places: $this->inexact(), audio: $audio);
        $second = $this->decide($this->source(), places: $this->inexact(), audio: $audio);

        self::assertSame([DeliveryKind::Copy, $this->url('&mode=copy')], $this->answer($first));
        self::assertSame(['mp4', 'file', 0], [$first->selection?->container, $first->selection?->transport, $first->selection?->audioStreamIndex]);
        self::assertSame([DeliveryKind::Cached, $this->url('&mode=copy')], $this->answer($second));
    }

    /** Wrong places are better than silence. */
    public function testAnMp3FileWhoseCopyFailedIsDeliveredAsItIs(): void
    {
        $audio = $this->createStub(AudioRenditionPortInterface::class);
        $audio->method('prepareCopy')->willThrowException(new AudioRenditionFailedException('invalid input'));

        self::assertSame([DeliveryKind::Original, $this->url()], $this->answer($this->decide($this->source(), places: $this->inexact(), audio: $audio)));
    }

    /** The destination cannot open the container, so the original is no way out here. */
    public function testAFileInAnotherContainerWhoseCopyFailedIsConverted(): void
    {
        $audio = $this->createMock(AudioRenditionPortInterface::class);
        $audio->method('prepareCopy')->willThrowException(new AudioRenditionFailedException('invalid input'));
        $audio->expects(self::once())->method('prepare')->with($this->owner, self::anything(), self::anything(), AudioRenditionFormat::Opus, 128_000);
        $withoutAdts = new DeliveryDestination(['mp4', 'ogg'], audioCodecs: ['aac', 'opus']);

        $decision = $this->decide($this->source(MediaContainer::Aac, 'aac'), $withoutAdts, audio: $audio);

        self::assertSame([DeliveryKind::Encoded, $this->url('&format=opus')], $this->answer($decision));
    }

    public function testAPlayerThatReadsTheFileUpToThePlaceGetsTheOriginal(): void
    {
        $mpv = new DeliveryDestination(['mp3', 'mp4'], audioCodecs: ['mp3', 'aac'], findsPlacesInMp3: true);

        self::assertSame(DeliveryKind::Original, $this->decide($this->source(), $mpv, places: $this->unasked())->kind);
    }

    public function testAFileThatCannotBeCopiedIsDeliveredAsItIs(): void
    {
        $withoutMp4 = new DeliveryDestination(['mp3'], audioCodecs: ['mp3']);
        $withoutHash = $this->source(hash: null);

        self::assertSame(DeliveryKind::Original, $this->decide($this->source(), $withoutMp4, places: $this->inexact())->kind);
        self::assertSame(DeliveryKind::Original, $this->decide($withoutHash, places: $this->inexact())->kind);
    }

    public function testAFormatThatTheDestinationCannotDecodeIsConvertedAndAskingBeginsIt(): void
    {
        $audio = $this->createMock(AudioRenditionPortInterface::class);
        $audio->expects(self::exactly(2))->method('prepare')
            ->with($this->owner, $this->file->toString(), '/books/part 1.mp3', AudioRenditionFormat::Opus, 128_000, 3_600_000)
            ->willReturn(null, AudioRendition::complete(AudioRenditionFormat::Opus, '/part.opus'));
        $source = $this->source(MediaContainer::Wma, 'wmav2');

        $first = $this->decide($source, audio: $audio);
        $second = $this->decide($source, audio: $audio);

        self::assertSame([DeliveryKind::Encoded, $this->url('&format=opus')], $this->answer($first));
        self::assertSame('audio_codec_unsupported', $first->reason);
        self::assertSame([DeliveryKind::Cached, $this->url('&format=opus')], $this->answer($second));
        self::assertNull($second->reason);
    }

    public function testADestinationWithoutOpusGetsAac(): void
    {
        $audio = $this->createMock(AudioRenditionPortInterface::class);
        $audio->expects(self::once())->method('prepare')->with(self::anything(), self::anything(), self::anything(), AudioRenditionFormat::Aac, 96_000);

        $decision = $this->decide(
            $this->source(MediaContainer::Wma, 'wmav2'),
            new DeliveryDestination(['aac', 'mp3', 'mp4'], audioCodecs: ['aac', 'mp3']),
            audio: $audio,
            maxBitrate: 96,
        );

        self::assertSame(DeliveryKind::Encoded, $decision->kind);
    }

    public function testAMemberWithTwoConversionsUnderWayIsToldToAskAgain(): void
    {
        $audio = $this->createStub(AudioRenditionPortInterface::class);
        $audio->method('prepare')->willThrowException(new AudioRenditionBusyException('The member has as many unfinished conversions as one may have.'));

        $decision = $this->decide($this->source(MediaContainer::Wma, 'wmav2'), audio: $audio);

        self::assertSame([DeliveryKind::Encoded, null], $this->answer($decision));
    }

    /** @param list<string> $containers */
    #[TestWith([['ogg'], 20 * 3_600_000, DeliveryKind::Encoded, 'audio_codec_unsupported'])]
    #[TestWith([['ogg'], 20 * 3_600_000 + 1, DeliveryKind::Incompatible, 'audio_too_long_to_convert'])]
    #[TestWith([['aac'], 10 * 3_600_000, DeliveryKind::Encoded, 'audio_codec_unsupported'])]
    #[TestWith([['aac'], 10 * 3_600_000 + 1, DeliveryKind::Incompatible, 'audio_too_long_to_convert'])]
    #[TestWith([['mp3'], 10 * 3_600_000 + 1, DeliveryKind::Incompatible, 'audio_too_long_to_convert'])]
    public function testAFileThatTakesTooLongToConvertIsRefusedBeforeItBegins(array $containers, int $lengthMs, DeliveryKind $kind, string $reason): void
    {
        $audio = $this->createMock(AudioRenditionPortInterface::class);
        $audio->expects($kind === DeliveryKind::Encoded ? self::once() : self::never())->method('prepare');

        $destination = new DeliveryDestination($containers, audioCodecs: ['opus', 'aac', 'mp3']);
        $decision = $this->decide($this->source(MediaContainer::Wma, 'wmav2', $lengthMs), $destination, audio: $audio);

        self::assertSame([$kind, $reason], [$decision->kind, $decision->reason]);
    }

    public function testAnOriginalMayHaveAnyLength(): void
    {
        $decision = $this->decide($this->source(MediaContainer::Mpeg4Audio, 'aac', 80 * 3_600_000));

        self::assertSame(DeliveryKind::Original, $decision->kind);
    }

    public function testAConversionThatFailedOrIsTurnedOffSaysThatTheFileCannotPlayHere(): void
    {
        $audio = $this->createStub(AudioRenditionPortInterface::class);
        $audio->method('prepare')->willThrowException(new AudioRenditionFailedException('invalid input'));
        $source = $this->source(MediaContainer::Wma, 'wmav2');

        $failed = $this->decide($source, audio: $audio);
        $off = $this->decide($source, isConversionOn: false);
        $unplayable = $this->decide($source, new DeliveryDestination(['webm'], audioCodecs: ['opus']));

        self::assertSame([DeliveryKind::Incompatible, 'audio_codec_unsupported', null], [$failed->kind, $failed->reason, $failed->url]);
        self::assertSame([DeliveryKind::Incompatible, 'audio_transcoding_disabled'], [$off->kind, $off->reason]);
        self::assertSame([DeliveryKind::Incompatible, 'audio_codec_unsupported'], [$unplayable->kind, $unplayable->reason]);
    }

    private function decide(
        SpokenSource $source,
        ?DeliveryDestination $destination = null,
        ?Mp3PlacesInterface $places = null,
        ?AudioRenditionPortInterface $audio = null,
        int $maxBitrate = 320,
        bool $isConversionOn = true,
    ): DeliveryDecision {
        $sources = $this->createMock(SpokenSourcePortInterface::class);
        $sources->expects(self::once())->method('source')->with($this->owner, $this->file)->willReturn($source);
        $settings = $this->createStub(SystemSettingsPortInterface::class);
        $settings->method('get')->willReturnCallback(static fn (string $key): mixed => $key === TranscodeSettingDefinitions::ENABLED ? $isConversionOn : $maxBitrate);
        $policy = new MediaExecutionPolicy(new DeploymentProfile());
        $audio ??= $this->createStub(AudioRenditionPortInterface::class);

        return new SpokenDelivery(
            $sources,
            new DeliveryCompatibility($policy),
            $places ?? $this->createStub(Mp3PlacesInterface::class),
            $audio,
            $policy,
            $settings,
            new SpokenConversion($audio, $settings),
        )->decide($this->owner, $this->file, $destination ?? new DeliveryDestination(
            ['mp3', 'flac', 'ogg', 'mp4', 'aac'],
            audioCodecs: ['mp3', 'flac', 'opus', 'vorbis', 'aac'],
        ));
    }

    private function source(
        MediaContainer $container = MediaContainer::Mp3,
        string $codec = 'mp3',
        int $lengthMs = 3_600_000,
        ?string $hash = self::HASH,
    ): SpokenSource {
        return new SpokenSource(
            new SpokenFile($this->file, new PublicId(), new Uuid(), '/library/part 1.mp3', $lengthMs, $codec, 0, 1, sourceHash: $hash),
            '/books/part 1.mp3',
            $container,
        );
    }

    private function url(string $rendition = ''): string
    {
        return "/api/stream/original/spoken?id={$this->file->toString()}&owner={$this->owner->toString()}{$rendition}";
    }

    /** @return array{DeliveryKind, ?string} */
    private function answer(DeliveryDecision $decision): array
    {
        return [$decision->kind, $decision->url];
    }

    private function inexact(): Mp3PlacesInterface
    {
        $places = $this->createStub(Mp3PlacesInterface::class);
        $places->method('areInexact')->willReturn(true);

        return $places;
    }

    private function unasked(): Mp3PlacesInterface
    {
        $places = $this->createMock(Mp3PlacesInterface::class);
        $places->expects(self::never())->method('areInexact');

        return $places;
    }
}
