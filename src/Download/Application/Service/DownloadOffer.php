<?php

declare(strict_types=1);

namespace App\Download\Application\Service;

use App\Catalog\Application\Dto\VideoSourceMetadata;
use App\Catalog\Application\Port\VideoPortInterface;
use App\Download\Application\DTO\DownloadChoiceList;
use App\Download\Application\DTO\DownloadChoiceReason;
use App\Download\Application\DTO\DownloadDevice;
use App\Download\Application\DTO\DownloadRefusal;
use App\Download\Application\DTO\DownloadSource;
use App\Download\Application\DTO\OfferedDownload;
use App\Download\Application\Port\DownloadSourcePinsInterface;
use App\Download\Domain\Model\DownloadSelection;
use App\Download\Domain\Model\SourcePin;
use App\Media\Application\Port\MediaReadScopeProviderInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use InvalidArgumentException;

/**
 * Whether the choices offer a member a selection of a video for a device, and the source a
 * download of it is made from, read afresh as the estimate and the request each ask.
 */
final readonly class DownloadOffer
{
    public function __construct(
        private DownloadChoices $choices,
        private MediaReadScopeProviderInterface $scopes,
        private VideoPortInterface $videos,
        private DownloadSourcePinsInterface $pins,
    ) {
    }

    /**
     * The selection as the choices offer it now, or why they do not, with a member who may not
     * download refused.
     *
     * @throws InvalidArgumentException when the selection names what the video does not have
     */
    public function offer(Uuid $member, PublicId $video, DownloadDevice $device, DownloadSelection $selection): OfferedDownload|DownloadRefusal|DownloadChoiceReason
    {
        $choices = $this->choices($member, $video, $device);

        return $choices instanceof DownloadRefusal ? $choices : $this->offered($member, $choices, $selection);
    }

    /**
     * The selection checked against choices the member was given, its source read afresh.
     *
     * @throws InvalidArgumentException when the selection names what the video does not have
     */
    public function offered(Uuid $member, DownloadChoiceList $choices, DownloadSelection $selection): OfferedDownload|DownloadRefusal|DownloadChoiceReason
    {
        $refusal = $choices->refusalFor($selection);
        if ($refusal !== null) {
            return $refusal;
        }
        $source = $this->source($member, $choices->video);
        if ($source === null) {
            return DownloadRefusal::MediaUnavailable;
        }
        $selection = $selection->copying($choices->copiedAudio());

        return $source->leavesRoomForVideo($selection) ? new OfferedDownload($selection, $source) : DownloadChoiceReason::RateTooLow;
    }

    /**
     * The choices the video offers the device; a refusal of the member. A member whose download
     * permission is off is refused: the choices refuse every option for it, the Original first.
     */
    public function choices(Uuid $member, PublicId $video, DownloadDevice $device): DownloadChoiceList|DownloadRefusal
    {
        $choices = $this->choices->choices($member, $video, $device);

        return $choices instanceof DownloadChoiceList && $choices->original === DownloadChoiceReason::DownloadsDisabled
            ? DownloadRefusal::DownloadsDisabled
            : $choices;
    }

    /** The video's source as the member's libraries hold it now; null when they do not or its file cannot be read. */
    public function source(Uuid $member, PublicId $video): ?DownloadSource
    {
        $source = $this->videos->getSourceMetadata($video, $this->scopes->forUser($member)->getLibraries());
        $pin = $source === null ? null : $this->pin($source);

        return $source === null || $pin === null ? null : new DownloadSource($source, $pin);
    }

    /** A disc title's backup pins only its hash and catalogued size, which the encode does not compare. */
    private function pin(VideoSourceMetadata $source): ?SourcePin
    {
        return $source->discTitle === null ? $this->pins->pin($source->hash, $source->filePath) : new SourcePin($source->hash, $source->size, 0);
    }
}
