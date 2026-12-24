<?php

declare(strict_types=1);

namespace App\Tests\Unit\Download\Application\Service;

use App\Download\Application\DTO\DownloadChoiceFacts;
use App\Download\Application\DTO\DownloadChoiceList;
use App\Download\Application\DTO\DownloadChoiceReason;
use App\Download\Application\DTO\DownloadDevice;
use App\Download\Application\Service\DownloadChoiceRules;
use App\Shared\Domain\Model\PublicId;
use App\Transcode\Application\DTO\DownloadEncoder;
use App\Transcode\Application\DTO\LibplaceboDevice;
use App\Transcode\Application\DTO\QualifiedDownloadEncoders;
use App\Transcode\Application\DTO\RequestedQuality;
use App\Transcode\Domain\ValueObject\HardwareAccelerator;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class DownloadChoiceRulesTest extends TestCase
{
    public function testAV1IsNotOfferedToADeviceThatCannotDecodeIt(): void
    {
        $choices = $this->choices(device: $this->device(videoCodecs: ['h264', 'hevc']));

        self::assertSame(DownloadChoiceReason::DeviceCannotDecode, $this->codec($choices, 'av1')['reason']);
        self::assertSame(
            ['quality' => DownloadChoiceReason::DeviceCannotDecode, 'bitrate' => DownloadChoiceReason::DeviceCannotDecode, 'size' => DownloadChoiceReason::DeviceCannotDecode],
            $this->codec($choices, 'av1')['rateModes'],
        );
        self::assertNull($this->codec($choices, 'hevc')['reason']);
        self::assertNull($this->codec($choices, 'h264')['reason']);
    }

    public function testADiscTitleIsNeverOfferedAsItsOriginalButIsConverted(): void
    {
        $choices = $this->choices(discTitle: true, width: 720, height: 576);

        self::assertSame(DownloadChoiceReason::DiscTitle, $choices->original);
        self::assertNull($this->resolution($choices, 'source')['reason']);
        self::assertNull($this->codec($choices, 'h264')['reason']);
    }

    public function testADiscTitleThatFFmpegReadsOnlyInPartIsNotConverted(): void
    {
        $choices = $this->choices(discTitle: true, playsWhole: false, width: 720, height: 480);

        self::assertSame(DownloadChoiceReason::DiscTitle, $choices->original);
        self::assertSame([DownloadChoiceReason::ServerCannotEncode], $this->convertedReasons($choices));
    }

    public function testA1080pSourceOffersNothingAboveItAndOffersItsOwnSize(): void
    {
        $choices = $this->choices(width: 1920, height: 1080);

        self::assertSame(['id' => 'source', 'width' => 1920, 'height' => 1080, 'reason' => null], $this->resolution($choices, 'source'));
        foreach (['360p', '480p', '720p', '1080p'] as $tier) {
            self::assertNull($this->resolution($choices, $tier)['reason'], $tier);
        }
        foreach (['1440p', '4K', '6K', '8K', '10K', '12K'] as $tier) {
            self::assertSame(DownloadChoiceReason::AboveSource, $this->resolution($choices, $tier)['reason'], $tier);
        }
    }

    public function testAnUprightSourceIsOfferedItsTiersUpright(): void
    {
        $upright = $this->choices(width: 1080, height: 1920);

        self::assertSame(['id' => '720p', 'width' => 720, 'height' => 1280, 'reason' => null], $this->resolution($upright, '720p'));
        self::assertSame(['id' => '1080p', 'width' => 1080, 'height' => 1920, 'reason' => null], $this->resolution($upright, '1080p'));
        self::assertSame(DownloadChoiceReason::AboveSource, $this->resolution($upright, '1440p')['reason']);

        $broadcast = $this->choices(width: 544, height: 576, sampleAspectRatio: 32 / 17);
        self::assertSame(['id' => '480p', 'width' => 854, 'height' => 480, 'reason' => null], $this->resolution($broadcast, '480p'));
    }

    public function testAMemberCappedAt720pSeesLargerResolutionsAndTheOriginalAsCapped(): void
    {
        $choices = $this->choices(width: 1920, height: 1080, userCap: '720p');

        self::assertNull($this->resolution($choices, '720p')['reason']);
        self::assertSame(DownloadChoiceReason::UserCap, $this->resolution($choices, '1080p')['reason']);
        self::assertSame(DownloadChoiceReason::UserCap, $this->resolution($choices, 'source')['reason']);
        self::assertSame(DownloadChoiceReason::UserCap, $choices->original);
    }

    public function testATierThePolicyDoesNotQualifyIsOfferedWithItsReason(): void
    {
        $choices = $this->choices(width: 3840, height: 2160, policyTiers: ['360p', '480p', '720p', '1080p', '1440p']);

        self::assertNull($this->resolution($choices, '1440p')['reason']);
        self::assertSame(DownloadChoiceReason::QualityPolicy, $this->resolution($choices, '4K')['reason']);
        self::assertSame(DownloadChoiceReason::QualityPolicy, $this->resolution($choices, 'source')['reason']);
        self::assertNull($choices->original);
    }

    public function testAResolutionLargerThanTheDeviceDecodesIsOfferedWithTheDevicesReason(): void
    {
        $choices = $this->choices(width: 3840, height: 2160, device: $this->device(maxWidth: 1920, maxHeight: 1080));

        self::assertNull($this->resolution($choices, '1080p')['reason']);
        self::assertSame(DownloadChoiceReason::DeviceCannotDecode, $this->resolution($choices, '1440p')['reason']);
        self::assertSame(DownloadChoiceReason::DeviceCannotDecode, $this->resolution($choices, 'source')['reason']);
    }

    public function testAnHdrSourceOnADeviceWithoutAnHdrDisplayOffersSdrAndNamesWhyHdrIsMissing(): void
    {
        $device = $this->device(tenBitVideoCodecs: ['hevc', 'av1'], pqVideoCodecs: ['hevc', 'av1'], hdrDisplay: false);

        $choices = $this->choices(hdr: 'pq', device: $device);

        foreach (['hevc', 'av1'] as $codec) {
            self::assertNull($this->codec($choices, $codec)['reason'], $codec);
            self::assertSame(DownloadChoiceReason::DeviceCannotDecode, $this->codec($choices, $codec)['hdr']['reason'], $codec);
        }
    }

    public function testAMain10PqDeviceWithAnHdrDisplayKeepsHdrOnHevcAndAv1ButNotOnH264(): void
    {
        $device = $this->device(tenBitVideoCodecs: ['h264', 'hevc', 'av1'], pqVideoCodecs: ['h264', 'hevc', 'av1'], hdrDisplay: true);

        $choices = $this->choices(hdr: 'pq', device: $device);

        self::assertNull($this->codec($choices, 'hevc')['hdr']['reason']);
        self::assertNull($this->codec($choices, 'av1')['hdr']['reason']);
        self::assertSame(
            ['quality' => null, 'bitrate' => null, 'size' => null],
            $this->codec($choices, 'hevc')['hdr']['rateModes'],
        );
        self::assertSame(DownloadChoiceReason::ServerCannotEncode, $this->codec($choices, 'h264')['hdr']['reason']);
    }

    public function testHdrIsKeptOnlyForTheTransferFunctionTheDeviceDeclares(): void
    {
        $device = $this->device(tenBitVideoCodecs: ['hevc'], pqVideoCodecs: ['hevc'], hdrDisplay: true);

        $choices = $this->choices(hdr: 'hlg', device: $device);

        self::assertSame(DownloadChoiceReason::DeviceCannotDecode, $this->codec($choices, 'hevc')['hdr']['reason']);
    }

    public function testAnSdrSourceHasNoHdrToKeep(): void
    {
        $device = $this->device(tenBitVideoCodecs: ['hevc'], pqVideoCodecs: ['hevc'], hdrDisplay: true);

        self::assertSame(DownloadChoiceReason::AboveSource, $this->codec($this->choices(device: $device), 'hevc')['hdr']['reason']);
    }

    public function testVvcIsDecodedAtTenBitsForSdrAndHdrDownloads(): void
    {
        $encoders = new QualifiedDownloadEncoders(str_repeat('a', 32), [
            new DownloadEncoder('libvvenc', 'vvc', HardwareAccelerator::None, '', [10 => ['quality' => 'qp', 'bitrate' => 'vbr', 'size' => 'vbr']]),
        ]);
        $withoutTenBit = $this->device(videoCodecs: ['h264', 'hevc', 'av1', 'vvc'], tenBitVideoCodecs: []);
        $withTenBit = $this->device(
            videoCodecs: ['h264', 'hevc', 'av1', 'vvc'],
            tenBitVideoCodecs: ['vvc'],
            pqVideoCodecs: ['vvc'],
            hdrDisplay: true,
        );

        $refused = $this->choices(device: $withoutTenBit, encoders: $encoders);
        self::assertSame(DownloadChoiceReason::DeviceCannotDecode, $this->codec($refused, 'vvc')['reason']);
        $offered = $this->choices(device: $withTenBit, encoders: $encoders);
        self::assertNull($this->codec($offered, 'vvc')['reason']);
        self::assertSame(
            ['quality' => null, 'bitrate' => null, 'size' => null],
            $this->codec($offered, 'vvc')['rateModes'],
        );
        $hdr = $this->choices(hdr: 'pq', device: $withTenBit, encoders: $encoders);
        self::assertNull($this->codec($hdr, 'vvc')['hdr']['reason']);
        self::assertSame(
            ['quality' => null, 'bitrate' => null, 'size' => null],
            $this->codec($hdr, 'vvc')['hdr']['rateModes'],
        );
    }

    public function testACodecOrRateModeNoQualifiedEncoderCoversIsOfferedWithTheServersReason(): void
    {
        $encoders = new QualifiedDownloadEncoders(str_repeat('a', 32), [
            $this->encoder('libx264', 'h264', [8 => ['quality' => 'crf', 'bitrate' => 'vbr']]),
            $this->encoder('libx265', 'hevc', [8 => ['quality' => 'crf', 'bitrate' => 'vbr', 'size' => 'vbr']]),
        ]);

        $choices = $this->choices(encoders: $encoders);

        self::assertSame(DownloadChoiceReason::ServerCannotEncode, $this->codec($choices, 'av1')['reason']);
        self::assertNull($this->codec($choices, 'h264')['reason']);
        self::assertSame(
            ['quality' => null, 'bitrate' => null, 'size' => DownloadChoiceReason::ServerCannotEncode],
            $this->codec($choices, 'h264')['rateModes'],
        );
    }

    #[TestWith([null])]
    #[TestWith([0.0])]
    public function testABitrateIsNotOfferedForASourceOfUnknownLengthWhileASizeAndAQualityAre(?float $duration): void
    {
        $modes = $this->codec($this->choices(duration: $duration), 'h264')['rateModes'];

        self::assertEquals(['quality' => null, 'bitrate' => DownloadChoiceReason::DurationUnknown, 'size' => null], $modes);
    }

    public function testAServerWhoseWorkerPublishedNoDownloadEncodersEncodesNoCodec(): void
    {
        $choices = $this->choices(encoders: null);

        foreach (['h264', 'hevc', 'av1'] as $codec) {
            self::assertSame(DownloadChoiceReason::ServerCannotEncode, $this->codec($choices, $codec)['reason'], $codec);
        }
        self::assertNull($choices->original);
    }

    public function testAProfile5SourceOffersHdr10OnHevcAndAv1ToAPqHdrDeviceAndSdrOnEveryCodec(): void
    {
        $device = $this->device(tenBitVideoCodecs: ['hevc', 'av1'], pqVideoCodecs: ['hevc', 'av1'], hdrDisplay: true);

        $choices = $this->choices(videoCodec: 'hevc', dolbyVisionProfile: 5, device: $device, encoders: self::withDevices([self::lavapipe()]));

        foreach (['h264', 'hevc', 'av1'] as $codec) {
            self::assertNull($this->codec($choices, $codec)['reason'], $codec);
        }
        self::assertNull($this->codec($choices, 'hevc')['hdr']['reason']);
        self::assertNull($this->codec($choices, 'av1')['hdr']['reason']);
        self::assertSame(DownloadChoiceReason::ServerCannotEncode, $this->codec($choices, 'h264')['hdr']['reason']);
        self::assertSame(DownloadChoiceReason::DolbyVisionProfile, $choices->original, 'The Original goes only to a device that decodes profile 5.');
    }

    public function testAProfile5SourceIsConvertedOnlyIntoEncodersItsLibplaceboDeviceFeeds(): void
    {
        $device = $this->device(tenBitVideoCodecs: ['hevc', 'av1'], pqVideoCodecs: ['hevc', 'av1'], hdrDisplay: true);
        $lavapipe = new LibplaceboDevice('lavapipe', 'llvmpipe (LLVM 19.1.7, 256 bits)', '', ['libx264' => [8], 'libx265' => [8]]);

        $choices = $this->choices(dolbyVisionProfile: 5, device: $device, encoders: self::withDevices([$lavapipe]));

        self::assertNull($this->codec($choices, 'hevc')['reason']);
        self::assertSame(DownloadChoiceReason::ServerCannotEncode, $this->codec($choices, 'hevc')['hdr']['reason']);
        self::assertSame(DownloadChoiceReason::ServerCannotEncode, $this->codec($choices, 'av1')['reason']);
    }

    public function testOnLavapipeA2160pProfile5SourceIsConvertedUpTo1080p(): void
    {
        $choices = $this->choices(width: 3840, height: 2160, dolbyVisionProfile: 5, encoders: self::withDevices([self::lavapipe()]));

        self::assertNull($this->resolution($choices, '1080p')['reason']);
        self::assertSame(DownloadChoiceReason::ServerCannotEncode, $this->resolution($choices, '1440p')['reason']);
        self::assertSame(DownloadChoiceReason::ServerCannotEncode, $this->resolution($choices, '4K')['reason']);
        self::assertSame(DownloadChoiceReason::ServerCannotEncode, $this->resolution($choices, RequestedQuality::SOURCE)['reason']);
        $upright = $this->choices(width: 2160, height: 3840, dolbyVisionProfile: 5, encoders: self::withDevices([self::lavapipe()]));
        self::assertNull($this->resolution($upright, '1080p')['reason']);
        self::assertSame(DownloadChoiceReason::ServerCannotEncode, $this->resolution($upright, '1440p')['reason']);
        self::assertNull($this->resolution($this->choices(width: 3840, height: 2160, encoders: self::withDevices([self::lavapipe()])), '4K')['reason'], 'Other sources keep the software tone map at every size.');
    }

    public function testWithoutALibplaceboDeviceAProfile5SourceIsOfferedOnlyAsItsOriginalToADeviceThatDecodesProfile5(): void
    {
        $profile5 = $this->choices(width: 3840, height: 2160, dolbyVisionProfile: 5, device: $this->device(dolbyVisionProfiles: [5]));
        $noProfile5 = $this->choices(width: 3840, height: 2160, dolbyVisionProfile: 5, device: $this->device(dolbyVisionProfiles: [8]));

        self::assertNull($profile5->original);
        self::assertSame(DownloadChoiceReason::DolbyVisionProfile, $noProfile5->original);
        foreach ([$profile5, $noProfile5] as $choices) {
            self::assertSame([DownloadChoiceReason::DolbyVisionProfile], $this->convertedReasons($choices));
        }
    }

    public function testADolbyVisionProfile8SourceIsConvertedFromItsBaseLayer(): void
    {
        $choices = $this->choices(dolbyVisionProfile: 8, device: $this->device(dolbyVisionProfiles: []));

        self::assertNull($choices->original);
        self::assertNull($this->codec($choices, 'hevc')['reason']);
    }

    public function testWithNoDownloadSlotsOnlyTheOriginalIsOffered(): void
    {
        $choices = $this->choices(downloadSlots: 0);

        self::assertNull($choices->original);
        self::assertSame([DownloadChoiceReason::NoDownloadSlots], $this->convertedReasons($choices));
    }

    public function testAMemberWithoutTheDownloadPermissionIsOfferedNothing(): void
    {
        $choices = $this->choices(downloadsAllowed: false, downloadSlots: 0);

        self::assertSame(DownloadChoiceReason::DownloadsDisabled, $choices->original);
        self::assertSame([DownloadChoiceReason::DownloadsDisabled], $this->convertedReasons($choices));
    }

    public function testAnOriginalTheDeviceCannotPlayIsOfferedWithTheDevicesReason(): void
    {
        self::assertSame(DownloadChoiceReason::DeviceCannotDecode, $this->choices(originalPlays: false)->original);
    }

    public function testAnHdrOriginalNeedsTheDeviceToShowItsTransferFunction(): void
    {
        $hdr = $this->device(tenBitVideoCodecs: ['hevc'], pqVideoCodecs: ['hevc'], hdrDisplay: true);

        self::assertNull($this->choices(videoCodec: 'hevc', hdr: 'pq', device: $hdr)->original);
        self::assertSame(DownloadChoiceReason::DeviceCannotDecode, $this->choices(videoCodec: 'hevc', hdr: 'pq')->original);
    }

    public function testAnAudioTrackIsCopiedOnlyWhenTheDevicePlaysItAndMp4CarriesIt(): void
    {
        $streams = [
            ['streamIndex' => 1, 'codec' => 'ac3', 'channels' => 6, 'language' => 'eng', 'title' => 'Surround', 'default' => true],
            ['streamIndex' => 2, 'codec' => 'aac', 'channels' => 2, 'language' => 'eng', 'title' => 'Stereo', 'default' => false],
            ['streamIndex' => 3, 'codec' => 'dts', 'channels' => 6, 'language' => 'dan', 'title' => null, 'default' => false],
            ['streamIndex' => 4, 'codec' => 'eac3', 'channels' => 8, 'language' => 'eng', 'title' => null, 'default' => false],
        ];

        $withoutAc3 = $this->choices(audioStreams: $streams, device: $this->device(audioCodecs: ['aac', 'dts', 'eac3'], maxAudioChannels: 6));
        $withAc3 = $this->choices(audioStreams: $streams, device: $this->device(audioCodecs: ['aac', 'ac3', 'dts', 'eac3'], maxAudioChannels: 6));

        self::assertSame(['convert', 'copy', 'convert', 'convert'], array_column($withoutAc3->audioTracks, 'action'));
        self::assertSame(['copy', 'copy', 'convert', 'convert'], array_column($withAc3->audioTracks, 'action'));
        self::assertSame([1, 2, 3, 4], array_column($withAc3->audioTracks, 'streamIndex'));
    }

    public function testTextSubtitlesTravelSoftAndImageSubtitlesOnlyBurnedIn(): void
    {
        $tracks = [
            ['key' => 's3', 'codec' => 'subrip', 'language' => 'eng', 'title' => '', 'default' => true, 'forced' => false, 'sdh' => false, 'text' => true],
            ['key' => 's4', 'codec' => 'hdmv_pgs_subtitle', 'language' => 'dan', 'title' => 'Danish', 'default' => false, 'forced' => false, 'sdh' => false, 'text' => false],
        ];

        $choices = $this->choices(subtitleTracks: $tracks);

        self::assertSame(['soft', 'burn_in'], array_column($choices->subtitleTracks, 'delivery'));
        self::assertSame([null, DownloadChoiceReason::ImageSubtitle], array_column($choices->subtitleTracks, 'reason'));
    }

    /** @return list<?DownloadChoiceReason> */
    private function convertedReasons(DownloadChoiceList $choices): array
    {
        $reasons = array_column($choices->resolutions, 'reason');
        foreach ($choices->codecs as $codec) {
            $reasons = [...$reasons, $codec['reason'], ...array_values($codec['rateModes']), $codec['hdr']['reason'], ...array_values($codec['hdr']['rateModes'])];
        }

        return array_values(array_unique($reasons, SORT_REGULAR));
    }

    /** @return array{id: string, width: int, height: int, reason: ?DownloadChoiceReason} */
    private function resolution(DownloadChoiceList $choices, string $id): array
    {
        return array_find($choices->resolutions, static fn (array $resolution): bool => $resolution['id'] === $id)
            ?? self::fail(sprintf('No resolution "%s" is listed.', $id));
    }

    /** @return array{codec: string, reason: ?DownloadChoiceReason, rateModes: array<string, ?DownloadChoiceReason>, hdr: array{reason: ?DownloadChoiceReason, rateModes: array<string, ?DownloadChoiceReason>}} */
    private function codec(DownloadChoiceList $choices, string $codec): array
    {
        return array_find($choices->codecs, static fn (array $choice): bool => $choice['codec'] === $codec)
            ?? self::fail(sprintf('No codec "%s" is listed.', $codec));
    }

    /**
     * @param list<array{streamIndex: int, codec: ?string, channels: ?int, language: ?string, title: ?string, default: bool}> $audioStreams
     * @param list<array{key: string, codec: string, language: string, title: string, default: bool, forced: bool, sdh: bool, text: bool}> $subtitleTracks
     * @param list<string> $policyTiers
     */
    private function choices(
        int $width = 1920,
        int $height = 1080,
        string $videoCodec = 'h264',
        ?string $hdr = null,
        ?int $dolbyVisionProfile = null,
        bool $discTitle = false,
        bool $playsWhole = true,
        array $audioStreams = [['streamIndex' => 1, 'codec' => 'aac', 'channels' => 2, 'language' => 'eng', 'title' => null, 'default' => true]],
        array $subtitleTracks = [],
        ?DownloadDevice $device = null,
        ?QualifiedDownloadEncoders $encoders = new QualifiedDownloadEncoders(
            'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
            [
                new DownloadEncoder('libx264', 'h264', HardwareAccelerator::None, '', [8 => ['quality' => 'crf', 'bitrate' => 'vbr', 'size' => 'vbr']]),
                new DownloadEncoder('libx265', 'hevc', HardwareAccelerator::None, '', [
                    8 => ['quality' => 'crf', 'bitrate' => 'vbr', 'size' => 'vbr'],
                    10 => ['quality' => 'crf', 'bitrate' => 'vbr', 'size' => 'vbr'],
                ]),
                new DownloadEncoder('libsvtav1', 'av1', HardwareAccelerator::None, '', [
                    8 => ['quality' => 'crf', 'bitrate' => 'vbr', 'size' => 'vbr'],
                    10 => ['quality' => 'crf', 'bitrate' => 'vbr', 'size' => 'vbr'],
                ]),
            ],
        ),
        array $policyTiers = ['360p', '480p', '720p', '1080p', '1440p', '4K', '6K', '8K', '10K', '12K'],
        ?string $userCap = null,
        bool $downloadsAllowed = true,
        int $downloadSlots = 1,
        bool $originalPlays = true,
        ?float $duration = 1500.0,
        float $sampleAspectRatio = 1.0,
    ): DownloadChoiceList {
        return new DownloadChoiceRules()->choices(new DownloadChoiceFacts(
            video: new PublicId(),
            width: $width,
            height: $height,
            sampleAspectRatio: $sampleAspectRatio,
            duration: $duration,
            videoCodec: $videoCodec,
            hdr: $hdr,
            dolbyVisionProfile: $dolbyVisionProfile,
            discTitle: $discTitle,
            playsWhole: $playsWhole,
            audioStreams: $audioStreams,
            subtitleTracks: $subtitleTracks,
            device: $device ?? $this->device(),
            encoders: $encoders,
            policyTiers: $policyTiers,
            userCap: $userCap,
            downloadsAllowed: $downloadsAllowed,
            downloadSlots: $downloadSlots,
            originalPlays: $originalPlays,
        ));
    }

    /**
     * @param list<string> $videoCodecs
     * @param list<string> $audioCodecs
     * @param list<string> $tenBitVideoCodecs
     * @param list<string> $pqVideoCodecs
     * @param list<int> $dolbyVisionProfiles
     */
    private function device(
        array $videoCodecs = ['h264', 'hevc', 'av1'],
        array $audioCodecs = ['aac'],
        ?int $maxWidth = null,
        ?int $maxHeight = null,
        ?int $maxAudioChannels = null,
        array $tenBitVideoCodecs = [],
        array $pqVideoCodecs = [],
        array $dolbyVisionProfiles = [],
        bool $hdrDisplay = false,
    ): DownloadDevice {
        return new DownloadDevice(
            containers: ['mp4'],
            videoCodecs: $videoCodecs,
            audioCodecs: $audioCodecs,
            maxWidth: $maxWidth,
            maxHeight: $maxHeight,
            maxAudioChannels: $maxAudioChannels,
            tenBitVideoCodecs: $tenBitVideoCodecs,
            pqVideoCodecs: $pqVideoCodecs,
            dolbyVisionProfiles: $dolbyVisionProfiles,
            hdrDisplay: $hdrDisplay,
        );
    }

    /** @param list<LibplaceboDevice> $devices */
    private static function withDevices(array $devices): QualifiedDownloadEncoders
    {
        $modes = ['quality' => 'crf', 'bitrate' => 'vbr', 'size' => 'vbr'];

        return new QualifiedDownloadEncoders(str_repeat('a', 32), [
            new DownloadEncoder('libx264', 'h264', HardwareAccelerator::None, '', [8 => $modes]),
            new DownloadEncoder('libx265', 'hevc', HardwareAccelerator::None, '', [8 => $modes, 10 => $modes]),
            new DownloadEncoder('libsvtav1', 'av1', HardwareAccelerator::None, '', [8 => $modes, 10 => $modes]),
        ], $devices);
    }

    private static function lavapipe(): LibplaceboDevice
    {
        return new LibplaceboDevice('lavapipe', 'llvmpipe (LLVM 19.1.7, 256 bits)', '', ['libx264' => [8], 'libx265' => [8, 10], 'libsvtav1' => [8, 10]]);
    }

    /** @param array<int, array<string, string>> $controls */
    private function encoder(string $name, string $codec, array $controls): DownloadEncoder
    {
        return new DownloadEncoder($name, $codec, HardwareAccelerator::None, '', $controls);
    }
}
