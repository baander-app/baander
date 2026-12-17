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
     * @param ?int $width the tier's frame width; null for the source quality, which delivers the source's frame
     * @param ?int $height the tier's frame height; null for the source quality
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

    public function fitsSource(int $width, int $height): bool
    {
        return $this->isSource()
            ? $width >= 2 && $height >= 2
            : QualityTier::fromString($this->id)->fitsSource($width, $height);
    }
}
