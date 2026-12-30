<?php

declare(strict_types=1);

namespace App\Media\Application\Port;

use App\Media\Application\DTO\DeliveryDecision;
use App\Media\Application\DTO\DeliveryDestination;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

interface SpokenDeliveryPortInterface
{
    /**
     * How a file of a book or an episode reaches the destination so that a member can continue at any
     * place in it. A file that the destination cannot decode begins to be converted by this call; the
     * decision stays `encoded` until all of it is converted, and its URL plays from the beginning meanwhile.
     * It has no URL while the member has other conversions to wait for.
     *
     * @throws PlaybackMediaUnavailable when there is no such file, or the member cannot open its library
     */
    public function decide(Uuid $owner, PublicId $file, DeliveryDestination $destination): DeliveryDecision;
}
