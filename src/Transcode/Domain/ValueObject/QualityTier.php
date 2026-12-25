<?php

declare(strict_types=1);

namespace App\Transcode\Domain\ValueObject;

use InvalidArgumentException;
use JsonSerializable;

final readonly class QualityTier implements JsonSerializable
{
    public const string SOURCE = 'source';

    /**
     * The ladder's tier names, shortest frame first. API schemas and request validation enumerate the
     * tiers from this list; every name needs its definition in define().
     */
    public const array NAMES = ['360p', '480p', '720p', '1080p', '1440p', '4K', '6K', '8K', '10K', '12K'];

    /**
     * The Main tier limits of the HEVC levels the ladder declares and of those above it, by
     * general_level_idc (Rec. ITU-T H.265 (V11), Tables A.8 and A.9): MaxLumaPs, the largest
     * picture in luma samples; MaxLumaSr, the luma samples per second; and MaxBR and MaxCPB, scaled
     * by the Main profile's VCL factor of 1000 to bits per second and bits. A picture's width and
     * height may each reach Sqrt(MaxLumaPs * 8) (clause A.4.1).
     */
    private const array HEVC_LEVELS = [
        93 => [983_040, 33_177_600, 10_000_000, 10_000_000],
        120 => [2_228_224, 66_846_720, 12_000_000, 12_000_000],
        150 => [8_912_896, 267_386_880, 25_000_000, 25_000_000],
        186 => [35_651_584, 4_278_190_080, 240_000_000, 240_000_000],
        189 => [80_216_064, 4_812_963_840, 320_000_000, 240_000_000],
        210 => [142_606_336, 4_812_963_840, 320_000_000, 240_000_000],
        213 => [142_606_336, 8_556_380_160, 480_000_000, 480_000_000],
        216 => [142_606_336, 17_112_760_320, 960_000_000, 960_000_000],
    ];

    /** Level 8.5, which sets no limits, declared with the High tier flag that H.265 requires of it. */
    private const string HEVC_UNCONSTRAINED_LEVEL = 'hvc1.1.6.H255.B0';

    /** A tier's peak rate over its average rate. */
    public const float PEAK_RATIO = 1.5;

    /** The frame rate an encode is capped to. */
    private const int ENCODE_FRAME_RATE = 30;

    public function __construct(
        public string $name,
        public int $height,
        public int $width,
        public int $videoBitrate,
        public int $maxBitrate,
        public int $bufferSize,
        public string $codec,
        public string $rfc6381Codec,
    ) {
    }

    /** @return list<self> the ladder, shortest frame first */
    public static function ladder(): array
    {
        return array_map(self::define(...), self::NAMES);
    }

    public static function p360(): self
    {
        return self::define('360p');
    }

    public static function p480(): self
    {
        return self::define('480p');
    }

    public static function p720(): self
    {
        return self::define('720p');
    }

    public static function p1080(): self
    {
        return self::define('1080p');
    }

    public static function p1440(): self
    {
        return self::define('1440p');
    }

    public static function p4K(): self
    {
        return self::define('4K');
    }

    /**
     * Every tier's frame is 16:9 to the nearest even width; its peak rate is one and a half times its
     * average rate, and its buffer holds two seconds of the average rate.
     *
     * Tiers taller than 4K scale 4K's average rate by the 0.75th power of their pixel count over 4K's,
     * rounded to an even Mbps: a larger frame needs fewer bits per pixel for the same picture, and the
     * peak rate and buffer stay inside the declared level's Main tier. 6K and 8K declare level 6.2,
     * the 4K tier's level; 10K and 12K declare the lowest level whose Main tier holds the frame at the
     * 30 frames per second an encode is capped to, with the tier's peak rate and buffer: 6.3 and 7.
     *
     * @param value-of<self::NAMES> $name
     */
    private static function define(string $name): self
    {
        return match ($name) {
            '360p' => self::frame($name, 640, 360, 800_000, 'hvc1.1.6.L93.B0'),
            '480p' => self::frame($name, 854, 480, 1_400_000, 'hvc1.1.6.L93.B0'),
            '720p' => self::frame($name, 1280, 720, 2_800_000, 'hvc1.1.6.L93.B0'),
            '1080p' => self::frame($name, 1920, 1080, 5_000_000, 'hvc1.1.6.L120.B0'),
            '1440p' => self::frame($name, 2560, 1440, 10_000_000, 'hvc1.1.6.L150.B0'),
            '4K' => self::frame($name, 3840, 2160, 20_000_000, 'hvc1.1.6.L186.B0'),
            '6K' => self::frame($name, 6144, 3456, 40_000_000, 'hvc1.1.6.L186.B0'),
            '8K' => self::frame($name, 7680, 4320, 56_000_000, 'hvc1.1.6.L186.B0'),
            '10K' => self::frame($name, 10240, 5760, 88_000_000, 'hvc1.1.6.L189.B0'),
            '12K' => self::frame($name, 12288, 6912, 114_000_000, 'hvc1.1.6.L210.B0'),
        };
    }

    public function withRatesTimes(float $factor): self
    {
        return new self(
            name: $this->name,
            height: $this->height,
            width: $this->width,
            videoBitrate: (int) round($this->videoBitrate * $factor),
            maxBitrate: (int) round($this->maxBitrate * $factor),
            bufferSize: (int) round($this->bufferSize * $factor),
            codec: $this->codec,
            rfc6381Codec: $this->rfc6381Codec,
        );
    }

    private static function frame(string $name, int $width, int $height, int $videoBitrate, string $rfc6381Codec): self
    {
        return new self(
            name: $name,
            height: $height,
            width: $width,
            videoBitrate: $videoBitrate,
            maxBitrate: (int) ($videoBitrate * self::PEAK_RATIO),
            bufferSize: $videoBitrate * 2,
            codec: 'hvc1',
            rfc6381Codec: $rfc6381Codec,
        );
    }

    /**
     * The source's own quality: the encoder keeps the source's coded frame and sample aspect ratio,
     * rounded down to even dimensions for 4:2:0 output. The bitrates are those of the reference tier,
     * scaled by the ratio of the frame's pixels to that tier's, so the frame gets the bits per pixel
     * the ladder spends at its pixel count. The declared level is that of the tier that holds the
     * frame, which is the reference tier unless the frame lies in its margin or exceeds the
     * reference tier's level in width or height. A frame no tier holds declares the lowest level,
     * from the tallest tier's up, whose Main tier holds its picture, its luma samples at the
     * encode's frame rate, its peak rate and its buffer, which grow past the tallest tier's with
     * the frame's pixels; when no level does, it declares level 8.5.
     */
    public static function source(int $width, int $height): self
    {
        if ($width < 2 || $height < 2) {
            throw new InvalidArgumentException('The source quality needs a frame of at least 2x2.');
        }
        $width -= $width % 2;
        $height -= $height % 2;
        $reference = self::reference($width, $height);
        $level = self::holding($width, $height);
        $scale = static fn(int $bitrate): int => max(
            1_000,
            (int) round($bitrate * $width * $height / ($reference->width * $reference->height) / 1_000) * 1_000,
        );
        $maxBitrate = $scale($reference->maxBitrate);
        $bufferSize = $scale($reference->bufferSize);
        $holds = static fn(array $limits): bool => self::admitsPicture($limits[0], $width, $height)
            && $width * $height * self::ENCODE_FRAME_RATE <= $limits[1]
            && $maxBitrate <= $limits[2]
            && $bufferSize <= $limits[3];
        $lowest = self::levelIdc($level);
        $candidates = array_filter(self::HEVC_LEVELS, static fn(int $idc): bool => $idc >= $lowest, ARRAY_FILTER_USE_KEY);
        $declared = array_find_key($candidates, $holds);

        return new self(
            name: self::SOURCE,
            height: $height,
            width: $width,
            videoBitrate: $scale($reference->videoBitrate),
            maxBitrate: $maxBitrate,
            bufferSize: $bufferSize,
            codec: $level->codec,
            rfc6381Codec: $declared === null ? self::HEVC_UNCONSTRAINED_LEVEL : sprintf('hvc1.1.6.L%d.B0', $declared),
        );
    }

    /**
     * The reference tier of a frame: the smallest tier whose pixel count, with the common encoder
     * frame's margin over 4K, covers the frame's, or the tallest tier. Pixels rather than height, so
     * a frame far wider than 16:9 is not admitted and paid as the tier of its height; the margin
     * keeps DCI 4K (4096x2160) on the 4K tier.
     */
    public static function reference(int $width, int $height): self
    {
        [$commonWidth, $commonHeight] = EncoderProfile::COMMON_FRAME;
        $fourK = self::p4K();

        return self::smallestCovering($width * $height, $commonWidth * $commonHeight, $fourK->width * $fourK->height);
    }

    /**
     * The smallest tier whose own frame has at least the frame's pixels and whose level admits the
     * frame's width and height, so its level holds the frame; a frame no tier holds takes the
     * tallest tier.
     */
    public static function holding(int $width, int $height): self
    {
        $ladder = self::ladder();

        return array_find(
            $ladder,
            static fn(self $tier): bool => $tier->width * $tier->height >= $width * $height
                && self::admitsPicture(self::HEVC_LEVELS[self::levelIdc($tier)][0], $width, $height),
        ) ?? $ladder[array_key_last($ladder)];
    }

    /** Whether a level of the largest picture holds the frame's luma samples and, compared in integers, its width and height. */
    private static function admitsPicture(int $maxLumaPs, int $width, int $height): bool
    {
        return $width * $height <= $maxLumaPs && max($width, $height) ** 2 <= $maxLumaPs * 8;
    }

    /** The general_level_idc a ladder tier declares, read from its RFC 6381 codec string. */
    private static function levelIdc(self $tier): int
    {
        return (int) preg_replace('/\A.*\.L(\d+)\..*\z/', '$1', $tier->rfc6381Codec);
    }

    /** The smallest tier whose pixel count times numerator over denominator is at least the pixels, compared in integers. */
    private static function smallestCovering(int $pixels, int $numerator, int $denominator): self
    {
        $ladder = self::ladder();

        return array_find($ladder, static fn(self $tier): bool => $tier->width * $tier->height * $numerator >= $pixels * $denominator)
            ?? $ladder[array_key_last($ladder)];
    }

    /** A tier by its name in any letter case, or by its frame height, such as "2160p" for 4K. */
    public static function fromString(string $name): self
    {
        $key = strtolower($name);

        return array_find(
            self::ladder(),
            static fn(self $tier): bool => strtolower($tier->name) === $key || sprintf('%dp', $tier->height) === $key,
        ) ?? throw new InvalidArgumentException(sprintf('Unknown quality tier: "%s".', $name));
    }

    /** A tier from its name and the frame a job recorded for it, upright where that frame is. */
    public static function named(string $name, int $width, int $height): self
    {
        return $name === self::SOURCE ? self::source($width, $height) : self::fromString($name)->framing($width, $height);
    }

    public function isSource(): bool
    {
        return $this->name === self::SOURCE;
    }

    /**
     * The tier whose qualification under the quality policy admits this one: the tier itself, or for
     * the source quality the tier its bitrates come from.
     */
    public function qualifyingTier(): self
    {
        return $this->isSource() ? self::reference($this->width, $this->height) : $this;
    }

    /** The name a viewer reads: the frame's short side, followed for a tier named otherwise by its name, as in "2160p / 4K". */
    public function label(): string
    {
        $lines = sprintf('%dp', min($this->width, $this->height));

        return $this->name === $lines ? $lines : sprintf('%s / %s', $lines, $this->name);
    }

    public function equals(self $other): bool
    {
        return $this->name === $other->name;
    }

    /**
     * A ladder tier as it frames a source of this size and pixel shape: its frame stands upright for a
     * source that shows taller than wide, such as a phone's 1080x1920, which 1080p then takes whole. A
     * recording stored taller than wide that shows wider, such as DVB's 544x576, keeps the ladder's frame.
     */
    public function framing(int $width, int $height, float $sampleAspectRatio = 1.0): self
    {
        return $this->isSource() || $width * $sampleAspectRatio >= $height
            ? $this
            : clone($this, ['width' => $this->height, 'height' => $this->width]);
    }

    /**
     * Whether the tier, framed for the source, holds no more lines than it. The encoder scales a source
     * to the tier's frame and keeps the source's display aspect in the sample aspect ratio, so the
     * picture shows at the frame's short side: a longer one than the source's would enlarge it.
     */
    public function fitsSource(int $width, int $height): bool
    {
        return $width > 0
            && $height > 0
            && ($this->width < $this->height ? $this->width <= $width : $this->height <= $height);
    }

    /**
     * @return array{name: string, height: int, width: int, videoBitrate: int, maxBitrate: int, bufferSize: int, codec: string, rfc6381Codec: string}
     */
    public function jsonSerialize(): array
    {
        return [
            'name' => $this->name,
            'height' => $this->height,
            'width' => $this->width,
            'videoBitrate' => $this->videoBitrate,
            'maxBitrate' => $this->maxBitrate,
            'bufferSize' => $this->bufferSize,
            'codec' => $this->codec,
            'rfc6381Codec' => $this->rfc6381Codec,
        ];
    }
}
