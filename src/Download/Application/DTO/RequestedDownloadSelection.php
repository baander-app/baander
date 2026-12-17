<?php

declare(strict_types=1);

namespace App\Download\Application\DTO;

use App\Download\Domain\Model\DownloadSelection;
use App\Download\Domain\Model\RateMode;
use InvalidArgumentException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** A download's video and audio as a request names them, before the choices check them. */
#[Exclude]
final readonly class RequestedDownloadSelection
{
    /** The quality mode's levels run from 1, the lowest, to this one. */
    public const int QUALITY_LEVELS = 5;

    /** @param list<int> $audioStreams */
    public function __construct(
        public bool $original,
        public ?string $resolution,
        public ?string $videoCodec,
        public ?string $rateMode,
        public ?int $rateValue,
        public array $audioStreams,
        public bool $keepHdr,
    ) {
    }

    /** @throws InvalidArgumentException when a conversion misses a field, names a quality level outside 1 to QUALITY_LEVELS or carries no audio track */
    public function selection(): DownloadSelection
    {
        if ($this->original) {
            return DownloadSelection::original();
        }
        if ($this->resolution === null || $this->videoCodec === null || $this->rateMode === null || $this->rateValue === null) {
            throw new InvalidArgumentException('A converted download names its resolution, video codec, rate mode and rate.');
        }
        $mode = RateMode::tryFrom($this->rateMode) ?? throw new InvalidArgumentException(sprintf('No rate mode is named "%s".', $this->rateMode));
        if ($mode === RateMode::Quality && $this->rateValue > self::QUALITY_LEVELS) {
            throw new InvalidArgumentException(sprintf('A quality level is from 1 to %d.', self::QUALITY_LEVELS));
        }

        return DownloadSelection::converted($this->resolution, $this->videoCodec, $mode, $this->rateValue, $this->audioStreams, keepHdr: $this->keepHdr);
    }
}
