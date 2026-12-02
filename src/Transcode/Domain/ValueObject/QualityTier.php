<?php

declare(strict_types=1);

namespace App\Transcode\Domain\ValueObject;

use InvalidArgumentException;
use JsonSerializable;

final readonly class QualityTier implements JsonSerializable
{
    public const string SOURCE = 'source';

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

    public static function p360(): self
    {
        return new self(
            name: '360p',
            height: 360,
            width: 640,
            videoBitrate: 800_000,
            maxBitrate: 1_200_000,
            bufferSize: 1_600_000,
            codec: 'hvc1',
            rfc6381Codec: 'hvc1.1.6.L93.B0',
        );
    }

    public static function p480(): self
    {
        return new self(
            name: '480p',
            height: 480,
            width: 854,
            videoBitrate: 1_400_000,
            maxBitrate: 2_100_000,
            bufferSize: 2_800_000,
            codec: 'hvc1',
            rfc6381Codec: 'hvc1.1.6.L93.B0',
        );
    }

    public static function p720(): self
    {
        return new self(
            name: '720p',
            height: 720,
            width: 1280,
            videoBitrate: 2_800_000,
            maxBitrate: 4_200_000,
            bufferSize: 5_600_000,
            codec: 'hvc1',
            rfc6381Codec: 'hvc1.1.6.L93.B0',
        );
    }

    public static function p1080(): self
    {
        return new self(
            name: '1080p',
            height: 1080,
            width: 1920,
            videoBitrate: 5_000_000,
            maxBitrate: 7_500_000,
            bufferSize: 10_000_000,
            codec: 'hvc1',
            rfc6381Codec: 'hvc1.1.6.L120.B0',
        );
    }

    public static function p1440(): self
    {
        return new self(
            name: '1440p',
            height: 1440,
            width: 2560,
            videoBitrate: 10_000_000,
            maxBitrate: 15_000_000,
            bufferSize: 20_000_000,
            codec: 'hvc1',
            rfc6381Codec: 'hvc1.1.6.L150.B0',
        );
    }

    public static function p4K(): self
    {
        return new self(
            name: '4K',
            height: 2160,
            width: 3840,
            videoBitrate: 20_000_000,
            maxBitrate: 30_000_000,
            bufferSize: 40_000_000,
            codec: 'hvc1',
            rfc6381Codec: 'hvc1.1.6.L186.B0',
        );
    }

    /**
     * The source's own quality: the encoder keeps the source's coded frame and sample aspect ratio,
     * rounded down to even dimensions for 4:2:0 output. The bitrates are those of the smallest tier
     * at least as tall as the frame, or 4K, scaled by the ratio of the frame's pixels to that tier's,
     * so the frame gets the bits per pixel the ladder spends at its height.
     */
    public static function source(int $width, int $height): self
    {
        if ($width < 2 || $height < 2) {
            throw new InvalidArgumentException('The source quality needs a frame of at least 2x2.');
        }
        $width -= $width % 2;
        $height -= $height % 2;
        $reference = self::reference($height);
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
            codec: $reference->codec,
            rfc6381Codec: $reference->rfc6381Codec,
        );
    }

    /** The smallest tier at least as tall as the frame, or the tallest tier. */
    private static function reference(int $height): self
    {
        return array_find(
            [self::p360(), self::p480(), self::p720(), self::p1080(), self::p1440()],
            static fn(self $tier): bool => $tier->height >= $height,
        ) ?? self::p4K();
    }

    public static function fromString(string $name): self
    {
        return match (strtolower($name)) {
            '360p' => self::p360(),
            '480p' => self::p480(),
            '720p' => self::p720(),
            '1080p' => self::p1080(),
            '1440p' => self::p1440(),
            '4k', '2160p' => self::p4K(),
            default => throw new InvalidArgumentException(sprintf('Unknown quality tier: "%s".', $name)),
        };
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
        return $this->isSource() ? self::reference($this->height) : $this;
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
