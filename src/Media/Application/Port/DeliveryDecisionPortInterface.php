<?php

declare(strict_types=1);

namespace App\Media\Application\Port;

use App\Media\Application\DTO\DeliveryDecision;
use App\Media\Application\DTO\DeliveryDestination;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

interface DeliveryDecisionPortInterface
{
    /**
     * @param ?PublicId $party the party whose playback grant admits the video once the owner's own
     *                         libraries refuse it, and whose transcode slots a stream copy counts against
     */
    public function video(Uuid $owner, PublicId $id, DeliveryDestination $destination, ?string $requestId = null, ?PublicId $party = null): DeliveryDecision;

    /** @param ?PublicId $party the party whose playback grant admits the track once the owner's own libraries refuse it */
    public function track(Uuid $owner, PublicId $id, DeliveryDestination $destination, ?PublicId $party = null): DeliveryDecision;
}
