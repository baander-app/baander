<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg;

use App\Transcode\Domain\ValueObject\ColorSpace;
use App\Transcode\Domain\ValueObject\HardwareAccelerator;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Domain\ValueObject\ToneMapMethod;
use App\Transcode\Domain\ValueObject\VideoProbeResult;

final class VideoFilterBuilder
{
    public const string HDR_METADATA_DELETION = 'sidedata=mode=delete:type=MASTERING_DISPLAY_METADATA,sidedata=mode=delete:type=CONTENT_LIGHT_LEVEL';

    /** Source pixel formats a hardware decoder holds as NV12 surfaces. */
    private const array EIGHT_BIT_420 = ['yuv420p', 'yuvj420p'];

    /** @var list<string> */
    private array $filters = [];

    /** The format in which the tone map downloads the decoded surface; null without a tone map that does. */
    private ?string $toneMapDownload = null;

    private function __construct(
        private readonly HardwareAccelerator $accelerator,
    ) {
    }

    public static function create(HardwareAccelerator $accelerator = HardwareAccelerator::None): self
    {
        return new self($accelerator);
    }

    public function scale(QualityTier $tier): self
    {
        $filter = match ($this->accelerator) {
            HardwareAccelerator::Nvenc => sprintf('scale_cuda=%d:%d', $tier->width, $tier->height),
            HardwareAccelerator::Vaapi, HardwareAccelerator::Amf => sprintf('scale_vaapi=%d:%d', $tier->width, $tier->height),
            HardwareAccelerator::Qsv => sprintf('scale_qsv=%d:%d', $tier->width, $tier->height),
            default => sprintf('scale=%d:%d:flags=fast_bilinear', $tier->width, $tier->height),
        };
        $this->filters[] = $filter;

        return $this;
    }

    public function deinterlace(): self
    {
        $filter = match ($this->accelerator) {
            HardwareAccelerator::Nvenc => 'yadif_cuda',
            HardwareAccelerator::Vaapi, HardwareAccelerator::Amf => 'deinterlace_vaapi',
            HardwareAccelerator::Qsv => 'deinterlace_qsv',
            default => 'yadif',
        };
        $this->filters[] = $filter;

        return $this;
    }

    public function framerate(float $targetFps): self
    {
        if ($targetFps > 0) {
            $this->filters[] = sprintf('fps=%.3f', $targetFps);
        }

        return $this;
    }

    /**
     * @param bool $deletesHdrMetadata whether the tone-mapped picture loses the source's HDR10 mastering display
     *                                 and content light metadata. zscale drops it from each frame, but the filter
     *                                 graph keeps the source's copy as global side data, which the encoder writes
     *                                 into the sample entry and the bitstream; the sidedata filter deletes both.
     */
    public function tonemap(VideoProbeResult $probe, ToneMapMethod $method, ?ColorSpace $targetSpace = null, bool $deletesHdrMetadata = false): self
    {
        if ($probe->colorSpace === null || !$probe->colorSpace->isHdr()) {
            return $this;
        }

        if ($method === ToneMapMethod::None) {
            return $this;
        }

        // The tone map runs in software; the build has no tonemap_cuda. Frames that stay on the device, as
        // CUDA, VAAPI and QSV frames do and AMF's, which decodes and scales through VAAPI, are downloaded and
        // the picture is uploaded again. A VideoToolbox decode sets no hwaccel output format, so its frames
        // reach the filters in memory. zscale converts the tone-mapped RGB picture to planar 4:2:0 in every
        // chain. VAAPI encoders fail on a planar 4:2:0 surface (Mesa radeonsi: invalid VASurfaceID) and QSV
        // frames have no planar 4:2:0 format, so those families repack the picture as NV12 and upload that.
        // zscale does not output NV12: ending in it directly hands the RGB picture to an auto-inserted
        // swscale, which clips values above 1.0 that zscale keeps.
        [$download, $repack, $upload] = match ($this->accelerator) {
            HardwareAccelerator::None, HardwareAccelerator::VideoToolbox => [null, null, null],
            HardwareAccelerator::Nvenc => [self::surfaceFormat($probe), null, 'hwupload_cuda'],
            HardwareAccelerator::Vaapi, HardwareAccelerator::Qsv, HardwareAccelerator::Amf => [self::surfaceFormat($probe), 'nv12', 'hwupload'],
        };
        $chain = self::softwareToneMap($method, $probe->colorSpace, $targetSpace ?? ColorSpace::bt709());
        if ($repack !== null) {
            $chain .= ',format=' . $repack;
        }
        if ($deletesHdrMetadata) {
            $chain .= ',' . self::HDR_METADATA_DELETION;
        }
        if ($download !== null) {
            $this->filters[] = 'hwdownload,format=' . $download;
            $this->toneMapDownload = $download;
        }
        $this->filters[] = $chain;
        if ($upload !== null) {
            $this->filters[] = $upload;
        }

        return $this;
    }

    /** The filters that map an HDR picture in memory to a planar 4:2:0 one of the target colours. */
    public static function softwareToneMap(ToneMapMethod $method, ColorSpace $source, ColorSpace $target): string
    {
        return self::hdrColours($source) . sprintf(
            ',zscale=t=linear:npl=100,format=gbrpf32le,zscale=p=%s,%s,zscale=t=%s:m=%s:r=tv,format=yuv420p',
            $target->primaries,
            $method->ffmpegParam(),
            $target->transfer,
            $target->matrix,
        );
    }

    /**
     * The filter that states an HDR source's colours on its frames. A frame carries the colours its
     * stream names, not those only the container does, and zscale refuses one that lacks any of the three,
     * while libplacebo and an encoder take it for SDR. Without a name an HDR picture is BT.2020.
     */
    public static function hdrColours(ColorSpace $source): string
    {
        return sprintf(
            'setparams=color_primaries=%s:color_trc=%s:colorspace=%s',
            in_array($source->primaries, ['smpte431', 'smpte432'], true) ? $source->primaries : 'bt2020',
            in_array($source->transfer, ['arib-std-b67', 'hlg'], true) ? 'arib-std-b67' : 'smpte2084',
            in_array($source->matrix, ['bt2020c', 'ictcp', 'gbr'], true) ? $source->matrix : 'bt2020nc',
        );
    }

    /**
     * Append hwupload at the end of the filter chain.
     * Used when software filters feed a hardware encoder.
     */
    public function appendHwupload(): self
    {
        if ($this->accelerator !== HardwareAccelerator::None && !empty($this->filters)) {
            $this->filters[] = 'hwupload';
        }

        return $this;
    }

    /**
     * The format in which a chain that leads with hwupload uploads a software frame: the one its tone map
     * downloads, so the frame reaches the tone map at the source's depth, and NV12 without such a tone
     * map, the format VAAPI encoders take.
     */
    public function uploadFormat(): string
    {
        return $this->toneMapDownload ?? 'nv12';
    }

    /**
     * @return list<string>
     */
    public function getFilters(): array
    {
        return $this->filters;
    }

    public function build(): string
    {
        if (empty($this->filters)) {
            return '';
        }

        return implode(',', $this->filters);
    }

    /**
     * The format hwdownload names: the decoded surface's own, NV12 for an 8-bit 4:2:0 source and P010 for a
     * 10-bit one, so a 10-bit picture reaches the tone map at 10 bits. CUDA and QSV transfer a frame in no
     * other format.
     */
    private static function surfaceFormat(VideoProbeResult $probe): string
    {
        return in_array($probe->pixFmt, self::EIGHT_BIT_420, true) ? 'nv12' : 'p010le';
    }
}
