<?php

declare(strict_types=1);

namespace App\Transcode\Application\DTO;

use App\Party\Application\DTO\PartyPlaybackGrant;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\DiscTitle;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class CopyPresentationInput
{
    public function __construct(
        public Uuid $owner,
        public Uuid $video,
        public string $sourceHash,
        public int $videoStreamIndex,
        public ?int $audioStreamIndex,
        public string $container,
        public int $width,
        public int $height,
        public string $requestId,
        /** The source's disc title: a Blu-ray title's video is copied, while a DVD title is always encoded. */
        public ?DiscTitle $discTitle = null,
        /** The party grant the copy plays under; it takes one of the party's transcode slots as an encode does. */
        public ?PartyPlaybackGrant $party = null,
        /** The copy keeps the source audio for a destination that passes it through, instead of converting it. */
        public bool $audioPassthrough = false,
    ) {
    }
}
