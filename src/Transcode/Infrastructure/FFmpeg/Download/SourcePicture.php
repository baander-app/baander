<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg\Download;

use InvalidArgumentException;

/**
 * What a download reads from its source's video stream and first frame beside the library probe:
 * the sample aspect ratio, the Dolby Vision profile, whether HDR mastering metadata is present and
 * whether the picture lies across the sides the library probe gives.
 */
final readonly class SourcePicture
{
    /**
     * @param int $sarNumerator the sample aspect ratio's horizontal part, of the picture as it shows
     * @param ?int $doviProfile the Dolby Vision profile the stream's configuration record names, or null without one
     * @param bool $quarterTurn whether FFmpeg turns the decoded frame a quarter from the sides the library probe gives,
     *                          which follow the stream's display matrix but not one of the frame's own
     */
    public function __construct(
        public int $sarNumerator = 1,
        public int $sarDenominator = 1,
        public ?int $doviProfile = null,
        public bool $masteringDisplay = false,
        public bool $contentLight = false,
        public bool $quarterTurn = false,
    ) {
        if ($sarNumerator < 1 || $sarDenominator < 1) {
            throw new InvalidArgumentException('A sample aspect ratio is positive.');
        }
    }

    /**
     * The sides of the decoded picture, from those the library probe gives.
     *
     * @return array{int, int}
     */
    public function turned(int $width, int $height): array
    {
        return $this->quarterTurn ? [$height, $width] : [$width, $height];
    }

    /** The width the frame shows at with square pixels, its height kept. */
    public function displayWidth(int $width): float
    {
        return $width * $this->sarNumerator / $this->sarDenominator;
    }

    /** Whether the stream is Dolby Vision profile 5, which has no base layer: only its RPU reshapes it into colours. */
    public function profile5(): bool
    {
        return $this->doviProfile === 5;
    }

    public function squarePixels(): bool
    {
        return $this->sarNumerator === $this->sarDenominator;
    }
}
