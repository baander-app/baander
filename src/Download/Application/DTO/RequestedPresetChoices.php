<?php

declare(strict_types=1);

namespace App\Download\Application\DTO;

use App\Download\Domain\Model\PresetChoices;
use App\Download\Domain\Model\RateMode;
use App\Transcode\Application\DTO\DownloadEncoder;
use App\Transcode\Application\DTO\RequestedQuality;
use InvalidArgumentException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class RequestedPresetChoices
{
    /** @param list<string> $audioLanguages */
    public function __construct(
        public string $resolution,
        public string $videoCodec,
        public string $rateMode,
        public int $rateValue,
        public array $audioLanguages,
        public ?string $subtitleLanguage,
        public bool $burnInSubtitles,
        public bool $keepHdr,
    ) {
    }

    /**
     * @throws InvalidArgumentException when the resolution is neither the source's nor a ladder tier, the codec is not
     *         one a download is encoded to, or a quality level is outside 1 to RequestedDownloadSelection::QUALITY_LEVELS
     */
    public function choices(): PresetChoices
    {
        if (!in_array($this->resolution, RequestedQuality::CHOICES, true)) {
            throw new InvalidArgumentException(sprintf('No download resolution is named "%s".', $this->resolution));
        }
        if (!in_array($this->videoCodec, DownloadEncoder::CODECS, true)) {
            throw new InvalidArgumentException(sprintf('No download is encoded to "%s".', $this->videoCodec));
        }
        $mode = RateMode::tryFrom($this->rateMode) ?? throw new InvalidArgumentException(sprintf('No rate mode is named "%s".', $this->rateMode));
        if ($mode === RateMode::Quality && $this->rateValue > RequestedDownloadSelection::QUALITY_LEVELS) {
            throw new InvalidArgumentException(sprintf('A quality level is from 1 to %d.', RequestedDownloadSelection::QUALITY_LEVELS));
        }

        return new PresetChoices(
            $this->resolution,
            $this->videoCodec,
            $mode,
            $this->rateValue,
            $this->audioLanguages,
            $this->subtitleLanguage,
            $this->burnInSubtitles,
            $this->keepHdr,
        );
    }
}
