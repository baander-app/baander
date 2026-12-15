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

    private static function frame(string $name, int $width, int $height, int $videoBitrate, string $rfc6381Codec): self
    {
        return new self(
            name: $name,
            height: $height,
            width: $width,
            videoBitrate: $videoBitrate,
            maxBitrate: intdiv($videoBitrate * 3, 2),
            bufferSize: $videoBitrate * 2,
            codec: 'hvc1',
            rfc6381Codec: $rfc6381Codec,
        );
    }

    /**
     * The source's own quality: the encoder keeps the source's coded frame and sample aspect ratio,
     * rounded down to even dimensions for 4:2:0 output. The bitrates are those of the reference tier,
     * scaled by the ratio of the frame's pixels to that tier's, so the frame gets the bits per pixel
     * the ladder spends at its pixel count. The declared level is that of the tier whose own frame
     * holds the frame's pixels, which is the reference tier unless the frame lies in its margin.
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

        return new self(
            name: self::SOURCE,
            height: $height,
            width: $width,
            videoBitrate: $scale($reference->videoBitrate),
            maxBitrate: $scale($reference->maxBitrate),
            bufferSize: $scale($reference->bufferSize),
            codec: $level->codec,
            rfc6381Codec: $level->rfc6381Codec,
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

    /** The smallest tier whose own frame has at least the frame's pixels, or the tallest tier: its level holds the frame. */
    public static function holding(int $width, int $height): self
    {
        return self::smallestCovering($width * $height, 1, 1);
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

    /** A tier from its name and the frame a job recorded for it; only the source quality reads the frame. */
    public static function named(string $name, int $width, int $height): self
    {
        return $name === self::SOURCE ? self::source($width, $height) : self::fromString($name);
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

    /** The name a viewer reads: the frame height, followed for a tier named otherwise by its name, as in "2160p / 4K". */
    public function label(): string
    {
        $height = sprintf('%dp', $this->height);

        return $this->name === $height ? $height : sprintf('%s / %s', $height, $this->name);
    }

    public function equals(self $other): bool
    {
        return $this->name === $other->name;
    }

    /**
     * The encoder scales a source to the tier's frame and keeps the source's display aspect in the
     * sample aspect ratio, so the picture shows at the tier's height: a tier taller than the source
     * would enlarge it. A source taller than wide also takes no tier wider than its coded width,
     * whose frame would spend several coded columns on each column the picture shows.
     */
    public function fitsSource(int $width, int $height): bool
    {
        return $width > 0
            && $height > 0
            && $this->height <= $height
            && ($width >= $height || $this->width <= $width);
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
