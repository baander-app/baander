<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg\Download;

/**
 * The subtitle a download draws into its picture, as files in its work directory: an ASS script, or an
 * image subtitle stream in Matroska with the canvas its pictures lie in.
 *
 * @phpstan-type ColourTags array{range: string, primaries: string, transfer: string, matrix: string}
 */
final readonly class DownloadBurnIn
{
    public const array BT709 = ['range' => 'tv', 'primaries' => 'bt709', 'transfer' => 'bt709', 'matrix' => 'bt709'];

    /**
     * @param string $identity what tells the drawn subtitle from another one: its key and revision
     * @param float $clock the timestamp in the file at which the source starts, in seconds
     * @param ?string $fontsDirectory the fonts attached to the source, for an ASS script
     * @param ?array{int, int} $canvas an image stream's canvas; null for an ASS script
     * @param bool $coversFrame whether the canvas covers the video's frame whatever its size, as a DVD's does
     * @param ColourTags $picture the colour tags of the picture an image stream is drawn on, by FFmpeg's names
     */
    public function __construct(
        public string $identity,
        public string $path,
        public float $clock = 0.0,
        public ?string $fontsDirectory = null,
        public ?array $canvas = null,
        public bool $coversFrame = false,
        public array $picture = self::BT709,
    ) {
    }

    /**
     * Where a canvas lies in the encoded frame, as width, height, left and top. One the size of the
     * source's frame covers it. Another one, such as a Blu-ray canvas over a film cropped to its
     * picture, is fitted whole into the frame at its own shape and centred, so that no line falls
     * outside the picture.
     *
     * @param array{int, int} $canvas
     * @return array{int, int, int, int}
     */
    public function placement(array $canvas, DownloadVideo $video): array
    {
        [$width, $height] = $video->frame();
        [$sourceWidth, $sourceHeight] = $video->picture->turned($video->probe->width, $video->probe->height);
        if ($this->coversFrame || $canvas === [$sourceWidth, $sourceHeight]) {
            return [$width, $height, 0, 0];
        }
        // A tier's frame has square pixels, the source's own frame the source's pixels.
        $pixelWidth = $video->tier === null ? $video->picture->displayWidth($sourceWidth) / $sourceWidth : 1.0;
        $scale = min($width * $pixelWidth / $canvas[0], $height / $canvas[1]);
        $even = static fn (float $side): int => 2 * (int) floor($side / 2 + 0.001);
        $fitted = [max(2, $even($canvas[0] * $scale / $pixelWidth)), max(2, $even($canvas[1] * $scale))];

        return [...$fitted, $even(($width - $fitted[0]) / 2), $even(($height - $fitted[1]) / 2)];
    }
}
