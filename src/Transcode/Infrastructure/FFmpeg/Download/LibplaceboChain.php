<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg\Download;

/**
 * The FFmpeg options and filters that run libplacebo on a Vulkan device.
 *
 * libplacebo links no Vulkan loader and takes the device FFmpeg creates, and FFmpeg names one filter
 * device per command. lavapipe needs no device node. A GPU's Vulkan device is derived from the VAAPI
 * device on its render node, because FFmpeg derives a VAAPI device back only from the device it was
 * itself derived from: libplacebo's software output is uploaded to a VAAPI encoder through
 * `hwupload=derive_device=vaapi`.
 *
 * The filter reshapes a Dolby Vision profile 5 picture by its RPU into BT.2020 PQ, and tone-maps to
 * BT.709 for SDR output. Peak detection is off, so every frame takes the same tone curve wherever a
 * chunk or a sample starts.
 */
final class LibplaceboChain
{
    public const string VAAPI_UPLOAD = 'hwupload=derive_device=vaapi';

    private const string SDR = 'colorspace=bt709:color_primaries=bt709:color_trc=bt709:range=tv';

    private const string PQ = 'colorspace=bt2020nc:color_primaries=bt2020:color_trc=smpte2084:range=tv';

    /**
     * @param string $vaapiDevice the render node a GPU's Vulkan device is derived from; empty for lavapipe
     * @return list<string>
     */
    public static function device(string $vaapiDevice): array
    {
        return $vaapiDevice === ''
            ? ['-init_hw_device', 'vulkan=pl:llvmpipe', '-filter_hw_device', 'pl']
            : ['-init_hw_device', 'vaapi=va:' . $vaapiDevice, '-init_hw_device', 'vulkan=pl@va', '-filter_hw_device', 'pl'];
    }

    /**
     * @param bool $hdr whether the picture comes out BT.2020 PQ; otherwise it is tone-mapped to BT.709
     * @param string $format the software pixel format libplacebo writes
     * @param ?array{int, int} $frame the frame it scales to, null to keep the input's
     * @param bool $applyDolbyVision whether the RPU reshapes the picture: a profile 5 picture has no other
     *        colours, while a profile 7 or 8 base layer is encoded as it is
     * @param string $scaler libplacebo's scaler preset for both directions; its `bicubic` is a B-spline, which blurs
     */
    public static function filter(bool $hdr, string $format, ?array $frame = null, bool $applyDolbyVision = true, string $scaler = 'lanczos'): string
    {
        $size = $frame === null ? '' : sprintf('w=%d:h=%d:downscaler=%s:upscaler=%s:', $frame[0], $frame[1], $scaler, $scaler);

        return sprintf('libplacebo=%s%s:format=%s:apply_dolbyvision=%d:peak_detect=0', $size, $hdr ? self::PQ : self::SDR, $format, (int) $applyDolbyVision);
    }
}
