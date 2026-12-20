<?php

declare(strict_types=1);

namespace App\Tests\Unit\Download\Application\Service;

use App\Download\Application\DTO\DownloadChoiceFacts;
use App\Download\Application\DTO\DownloadChoiceList;
use App\Download\Application\DTO\DownloadChoiceReason;
use App\Download\Application\DTO\DownloadDevice;
use App\Download\Application\Service\DownloadChoiceRules;
use App\Download\Application\Service\PresetSelection;
use App\Download\Domain\Model\DownloadSelection;
use App\Download\Domain\Model\PresetChoices;
use App\Download\Domain\Model\RateMode;
use App\Shared\Domain\Model\PublicId;
use App\Transcode\Application\DTO\DownloadEncoder;
use App\Transcode\Application\DTO\QualifiedDownloadEncoders;
use App\Transcode\Domain\ValueObject\HardwareAccelerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PresetSelectionTest extends TestCase
{
    private const array EVERY_MODE = ['quality' => 'crf', 'bitrate' => 'vbr', 'size' => 'vbr'];

    private const array AUDIO = [
        ['streamIndex' => 1, 'codec' => 'aac', 'channels' => 2, 'language' => 'eng', 'title' => null, 'default' => true],
    ];

    /** @return iterable<string, array{string, int, int, ?string, string}> the preset's resolution, the source's frame, the member's cap and the resolution a start takes */
    public static function ceilings(): iterable
    {
        yield 'a 4K preset on a 1080p source' => ['4K', 1920, 1080, null, '1080p'];
        yield 'a 4K preset on a 1920x800 source keeps its frame' => ['4K', 1920, 800, null, 'source'];
        yield 'a 1080p preset on a 1920x800 source keeps its frame' => ['1080p', 1920, 800, null, 'source'];
        yield 'a 720p preset on a 1920x800 source' => ['720p', 1920, 800, null, '720p'];
        yield 'a 1080p preset on a 4K source' => ['1080p', 3840, 2160, null, '1080p'];
        yield 'a 1080p preset on a 2560x1080 source' => ['1080p', 2560, 1080, null, '1080p'];
        yield 'a 1080p preset on a DVD' => ['1080p', 720, 480, null, 'source'];
        yield 'a source preset on a 4K source' => ['source', 3840, 2160, null, 'source'];
        yield 'a source preset under a 1080p cap' => ['source', 3840, 2160, '1080p', '1080p'];
        yield 'a 4K preset under a 720p cap' => ['4K', 1920, 1080, '720p', '720p'];
        yield 'a 4K preset on a 1920x800 source under a 720p cap' => ['4K', 1920, 800, '720p', '720p'];
    }

    #[DataProvider('ceilings')]
    public function testThePresetsResolutionIsACeilingClampedToTheSourceAndTheCap(string $ceiling, int $width, int $height, ?string $cap, string $expected): void
    {
        $selection = $this->resolve($this->preset(resolution: $ceiling), $this->choices(width: $width, height: $height, userCap: $cap));

        self::assertInstanceOf(DownloadSelection::class, $selection);
        self::assertSame($expected, $selection->resolution);
    }

    public function testAResolutionTheQualityPolicyRefusesIsNotClampedButAnswersItsReason(): void
    {
        $choices = $this->choices(width: 3840, height: 2160, policyTiers: ['360p', '480p', '720p', '1080p', '1440p']);

        self::assertSame(DownloadChoiceReason::QualityPolicy, $this->resolve($this->preset(resolution: '4K'), $choices));
    }

    public function testAnHevcPresetOnADeviceThatNoLongerDecodesHevcAnswersTheDevicesReason(): void
    {
        $choices = $this->choices(device: $this->device(videoCodecs: ['h264']));

        self::assertSame(DownloadChoiceReason::DeviceCannotDecode, $this->resolve($this->preset(videoCodec: 'hevc'), $choices));
    }

    public function testARateModeTheServerCannotEncodeAnswersItsReason(): void
    {
        $choices = $this->choices(encoders: [new DownloadEncoder('libx264', 'h264', HardwareAccelerator::None, '', [8 => ['bitrate' => 'vbr', 'size' => 'vbr']])]);

        self::assertSame(DownloadChoiceReason::ServerCannotEncode, $this->resolve($this->preset(rateMode: RateMode::Quality, rateValue: 3), $choices));
    }

    public function testAMemberWhoseDownloadsAreOffIsAnsweredThatReason(): void
    {
        self::assertSame(DownloadChoiceReason::DownloadsDisabled, $this->resolve($this->preset(), $this->choices(downloadsAllowed: false)));
    }

    public function testThePresetsRateAndCodecCarryOver(): void
    {
        $selection = $this->resolve($this->preset(videoCodec: 'hevc', rateMode: RateMode::Size, rateValue: 2_000_000_000), $this->choices());

        self::assertInstanceOf(DownloadSelection::class, $selection);
        self::assertSame(['hevc', RateMode::Size, 2_000_000_000, false], [$selection->videoCodec, $selection->rateMode, $selection->rateValue, $selection->original]);
    }

    public function testAnHdrPresetKeepsTheHdrOfAnHdrSourceOnADeviceThatShowsIt(): void
    {
        $choices = $this->choices(width: 3840, height: 2160, hdr: 'pq', device: $this->hdrDevice());

        $selection = $this->resolve($this->preset(videoCodec: 'hevc', keepHdr: true), $choices);

        self::assertInstanceOf(DownloadSelection::class, $selection);
        self::assertTrue($selection->keepHdr);
    }

    public function testAnHdrPresetMakesAnSdrDownloadOfAnSdrSource(): void
    {
        $selection = $this->resolve($this->preset(videoCodec: 'hevc', keepHdr: true), $this->choices(device: $this->hdrDevice()));

        self::assertInstanceOf(DownloadSelection::class, $selection);
        self::assertFalse($selection->keepHdr);
    }

    public function testAnHdrPresetOnADeviceThatNoLongerShowsHdrAnswersTheDevicesReason(): void
    {
        $choices = $this->choices(width: 3840, height: 2160, hdr: 'pq', device: $this->device(videoCodecs: ['h264', 'hevc']));

        self::assertSame(DownloadChoiceReason::DeviceCannotDecode, $this->resolve($this->preset(videoCodec: 'hevc', keepHdr: true), $choices));
    }

    /** @return iterable<string, array{list<string>, list<array{streamIndex: int, codec: ?string, channels: ?int, language: ?string, title: ?string, default: bool}>, list<int>}> */
    public static function audioLanguages(): iterable
    {
        $danish = ['streamIndex' => 1, 'codec' => 'aac', 'channels' => 2, 'language' => 'dan', 'title' => null, 'default' => false];
        $english = ['streamIndex' => 2, 'codec' => 'ac3', 'channels' => 6, 'language' => 'eng', 'title' => null, 'default' => true];
        $commentary = ['streamIndex' => 3, 'codec' => 'aac', 'channels' => 2, 'language' => 'eng', 'title' => 'Commentary', 'default' => false];
        $german = ['streamIndex' => 4, 'codec' => 'aac', 'channels' => 2, 'language' => 'ger', 'title' => null, 'default' => false];
        $french = ['streamIndex' => 5, 'codec' => 'aac', 'channels' => 2, 'language' => 'fre', 'title' => null, 'default' => true];

        yield 'Danish then English on an item without Danish' => [['dan', 'eng'], [$english, $commentary], [2]];
        yield 'Danish then English on an item with both' => [['dan', 'eng'], [$english, $danish], [1, 2]];
        yield 'neither language: the default track' => [['dan', 'eng'], [$german, $french], [5]];
        yield 'neither language and no default: the first track' => [['dan'], [$german, ['streamIndex' => 6, 'language' => 'ita', 'default' => false] + $german], [4]];
        yield 'no languages: the default track' => [[], [$danish, $english], [2]];
        yield 'two-letter and three-letter codes match' => [['da', 'en'], [$english, $danish], [1, 2]];
        yield 'a language twice takes its second track' => [['eng', 'eng'], [$commentary, $english], [2, 3]];
    }

    /**
     * @param list<string> $languages
     * @param list<array{streamIndex: int, codec: ?string, channels: ?int, language: ?string, title: ?string, default: bool}> $tracks
     * @param list<int> $expected
     */
    #[DataProvider('audioLanguages')]
    public function testTheAudioLanguagesResolveToTheItemsTracksInTheirOrder(array $languages, array $tracks, array $expected): void
    {
        $selection = $this->resolve($this->preset(audioLanguages: $languages), $this->choices(audioStreams: $tracks));

        self::assertInstanceOf(DownloadSelection::class, $selection);
        self::assertSame($expected, $selection->audioStreams);
    }

    public function testAStartCarriesNoSubtitlesYet(): void
    {
        $choices = $this->choices(subtitleTracks: [['key' => 's2', 'codec' => 'subrip', 'language' => 'eng', 'title' => '', 'default' => false, 'forced' => false, 'sdh' => false, 'text' => true]]);

        $selection = $this->resolve($this->preset(subtitleLanguage: 'eng'), $choices);

        self::assertInstanceOf(DownloadSelection::class, $selection);
        self::assertSame([[], null], [$selection->subtitleStreams, $selection->burnInSubtitleStream]);
    }

    private function resolve(PresetChoices $preset, DownloadChoiceList $choices): DownloadSelection|DownloadChoiceReason
    {
        return new PresetSelection()->resolve($preset, $choices);
    }

    /** @param list<string> $audioLanguages */
    private function preset(
        string $resolution = '1080p',
        string $videoCodec = 'h264',
        RateMode $rateMode = RateMode::Bitrate,
        int $rateValue = 4_000_000,
        array $audioLanguages = ['eng'],
        ?string $subtitleLanguage = null,
        bool $keepHdr = false,
    ): PresetChoices {
        return new PresetChoices($resolution, $videoCodec, $rateMode, $rateValue, $audioLanguages, $subtitleLanguage, false, $keepHdr);
    }

    /**
     * @param list<array{streamIndex: int, codec: ?string, channels: ?int, language: ?string, title: ?string, default: bool}> $audioStreams
     * @param list<array{key: string, codec: string, language: string, title: string, default: bool, forced: bool, sdh: bool, text: bool}> $subtitleTracks
     * @param ?list<DownloadEncoder> $encoders
     * @param list<string> $policyTiers
     */
    private function choices(
        int $width = 1920,
        int $height = 1080,
        ?string $hdr = null,
        array $audioStreams = self::AUDIO,
        array $subtitleTracks = [],
        ?DownloadDevice $device = null,
        ?array $encoders = null,
        array $policyTiers = ['360p', '480p', '720p', '1080p', '1440p', '4K', '6K', '8K', '10K', '12K'],
        ?string $userCap = null,
        bool $downloadsAllowed = true,
    ): DownloadChoiceList {
        return new DownloadChoiceRules()->choices(new DownloadChoiceFacts(
            video: new PublicId(),
            width: $width,
            height: $height,
            videoCodec: $hdr === null ? 'h264' : 'hevc',
            hdr: $hdr,
            dolbyVisionProfile: null,
            discTitle: false,
            audioStreams: $audioStreams,
            subtitleTracks: $subtitleTracks,
            device: $device ?? $this->device(),
            encoders: new QualifiedDownloadEncoders(str_repeat('a', 32), $encoders ?? [
                new DownloadEncoder('libx264', 'h264', HardwareAccelerator::None, '', [8 => self::EVERY_MODE]),
                new DownloadEncoder('libx265', 'hevc', HardwareAccelerator::None, '', [8 => self::EVERY_MODE, 10 => self::EVERY_MODE]),
            ]),
            policyTiers: $policyTiers,
            userCap: $userCap,
            downloadsAllowed: $downloadsAllowed,
            downloadSlots: 1,
            originalPlays: true,
        ));
    }

    /** @param list<string> $videoCodecs */
    private function device(array $videoCodecs = ['h264', 'hevc', 'av1']): DownloadDevice
    {
        return new DownloadDevice(containers: ['mp4'], videoCodecs: $videoCodecs, audioCodecs: ['aac']);
    }

    private function hdrDevice(): DownloadDevice
    {
        return new DownloadDevice(
            containers: ['mp4'],
            videoCodecs: ['h264', 'hevc'],
            audioCodecs: ['aac'],
            tenBitVideoCodecs: ['hevc'],
            pqVideoCodecs: ['hevc'],
            hdrDisplay: true,
        );
    }
}
