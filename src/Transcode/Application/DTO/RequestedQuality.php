<?php

declare(strict_types=1);

namespace App\Transcode\Application\DTO;

use App\Transcode\Domain\ValueObject\QualityTier;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class RequestedQuality
{
    public const string SOURCE = QualityTier::SOURCE;

    /** The ladder's tier names, for API schemas and request validation. */
    public const array TIERS = QualityTier::NAMES;

    /** Every manual quality: the source quality, then the ladder's tiers. */
    public const array CHOICES = [self::SOURCE, ...self::TIERS];

    /**
     * @param ?int $width the width of the tier's frame, which framing() turns upright; null for the source quality,
     *                    which delivers the source's frame
     * @param ?int $height the height of the tier's frame; null for the source quality
     */
    private function __construct(
        public string $id,
        public ?int $width,
        public ?int $height,
    ) {}

    public static function fromString(string $value): self
    {
        if (strtolower($value) === self::SOURCE) {
            return new self(self::SOURCE, null, null);
        }
        $tier = QualityTier::fromString($value);

        return new self($tier->name, $tier->width, $tier->height);
    }

    /**
     * The name of the ladder tier a frame of this size is held to, as the quality policy holds the
     * source quality: the smallest tier whose pixel count covers the frame's.
     */
    public static function referenceTier(int $width, int $height): string
    {
        return QualityTier::reference($width, $height)->name;
    }

    public function isSource(): bool
    {
        return $this->id === self::SOURCE;
    }

    /** The quality with the frame it gives a source of this size and pixel shape: upright for one that shows taller than wide. */
    public function framing(int $width, int $height, float $sampleAspectRatio): self
    {
        if ($this->isSource()) {
            return $this;
        }
        $tier = QualityTier::fromString($this->id)->framing($width, $height, $sampleAspectRatio);

        return new self($this->id, $tier->width, $tier->height);
    }

    /** Whether the quality, framed for the source, needs no larger picture than the source has. */
    public function fitsSource(int $width, int $height): bool
    {
        return $this->width === null || $this->height === null
            ? $width >= 2 && $height >= 2
            : QualityTier::named($this->id, $this->width, $this->height)->fitsSource($width, $height);
    }

    /** Whether the quality shows the source at its own size: the source quality, or a tier with as many lines as the source. */
    public function keepsSize(int $width, int $height): bool
    {
        return $this->width === null || $this->height === null
            || ($this->width < $this->height ? $this->width === $width : $this->height === $height);
    }
}
