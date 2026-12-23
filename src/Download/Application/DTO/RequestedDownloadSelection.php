<?php

declare(strict_types=1);

namespace App\Download\Application\DTO;

use App\Download\Domain\Model\DownloadSelection;
use InvalidArgumentException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** A download's video and tracks as a request names them, before the choices check them. */
#[Exclude]
final readonly class RequestedDownloadSelection
{
    /**
     * @param list<int> $audioStreams
     * @param list<string> $subtitles
     */
    public function __construct(
        public bool $original,
        public ?string $resolution,
        public ?string $videoCodec,
        public ?string $rateMode,
        public ?int $rateValue,
        public array $audioStreams,
        public array $subtitles,
        public ?string $burnInSubtitle,
        public bool $keepHdr,
    ) {
    }

    /** @throws InvalidArgumentException when a conversion misses a field, names a rate its mode does not have or a track twice */
    public function selection(): DownloadSelection
    {
        if ($this->original) {
            return DownloadSelection::original();
        }
        if ($this->resolution === null || $this->videoCodec === null || $this->rateMode === null || $this->rateValue === null) {
            throw new InvalidArgumentException('A converted download names its resolution, video codec, rate mode and rate.');
        }

        return DownloadSelection::converted(
            $this->resolution,
            $this->videoCodec,
            RequestedRate::mode($this->rateMode, $this->rateValue),
            $this->rateValue,
            $this->audioStreams,
            $this->subtitles,
            $this->burnInSubtitle,
            $this->keepHdr,
        );
    }
}
