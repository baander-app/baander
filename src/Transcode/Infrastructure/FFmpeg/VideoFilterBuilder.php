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
    private const string HDR_METADATA_DELETION = 'sidedata=mode=delete:type=MASTERING_DISPLAY_METADATA,sidedata=mode=delete:type=CONTENT_LIGHT_LEVEL';

    /** @var list<string> */
    private array $filters = [];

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

        $target = $targetSpace ?? ColorSpace::bt709();
        $chain = sprintf(
            'zscale=t=linear:npl=100,format=gbrpf32le,zscale=p=%s,%s,zscale=t=%s:m=%s:r=tv,format=yuv420p',
            $target->primaries,
            $method->ffmpegParam(),
            $target->transfer,
            $target->matrix,
        );
        if ($deletesHdrMetadata) {
            $chain .= ',' . self::HDR_METADATA_DELETION;
        }
        if ($this->accelerator === HardwareAccelerator::None) {
            $this->filters[] = $chain;

            return $this;
        }

        // Hardware: hybrid mode — hwdownload → SW tonemap → hwupload. The build has no tonemap_cuda,
        // so NVENC takes this chain too; its HDR frames are 10-bit, which hwdownload must name as p010le.
        $this->filters[] = $this->accelerator === HardwareAccelerator::Nvenc
            ? 'hwdownload,format=p010le'
            : 'hwdownload,format=nv12';
        $this->filters[] = $chain;
        $this->filters[] = $this->accelerator === HardwareAccelerator::Nvenc ? 'hwupload_cuda' : 'hwupload';

        return $this;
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
}
