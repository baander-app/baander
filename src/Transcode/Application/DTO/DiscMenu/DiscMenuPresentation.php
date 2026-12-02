<?php

declare(strict_types=1);

namespace App\Transcode\Application\DTO\DiscMenu;

/**
 * Authored cells that play once, loop, or end in a held still, as one browser video. A still
 * holds for its authored time in seconds, or until input when that time is null; the runtime
 * times a finite still and continues navigation itself.
 */
final readonly class DiscMenuPresentation
{
    public const array MODES = ['once', 'loop', 'still'];
    public const array ASPECTS = ['4:3', '16:9'];

    /**
     * @param 'once'|'loop'|'still' $mode
     * @param '4:3'|'16:9'          $aspect display aspect of the coded frame
     */
    public function __construct(
        public int $sequence,
        public string $mode,
        public string $aspect,
        public int $width,
        public int $height,
        public bool $ready,
        public ?float $stillSeconds = null,
    ) {
    }

    public function ready(): self
    {
        return new self($this->sequence, $this->mode, $this->aspect, $this->width, $this->height, true, $this->stillSeconds);
    }
}
