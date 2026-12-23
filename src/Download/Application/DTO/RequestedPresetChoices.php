<?php

declare(strict_types=1);

namespace App\Download\Application\DTO;

use App\Download\Domain\Model\PresetChoices;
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
     *         one a download is encoded to, or the rate one its mode does not have
     */
    public function choices(): PresetChoices
    {
        if (!in_array($this->resolution, RequestedQuality::CHOICES, true)) {
            throw new InvalidArgumentException(sprintf('No download resolution is named "%s".', $this->resolution));
        }
        if (!in_array($this->videoCodec, DownloadEncoder::CODECS, true)) {
            throw new InvalidArgumentException(sprintf('No download is encoded to "%s".', $this->videoCodec));
        }

        return new PresetChoices(
            $this->resolution,
            $this->videoCodec,
            RequestedRate::mode($this->rateMode, $this->rateValue),
            $this->rateValue,
            $this->audioLanguages,
            $this->subtitleLanguage,
            $this->burnInSubtitles,
            $this->keepHdr,
        );
    }
}
