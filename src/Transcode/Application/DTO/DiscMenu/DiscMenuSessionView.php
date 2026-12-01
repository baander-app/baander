<?php

declare(strict_types=1);

namespace App\Transcode\Application\DTO\DiscMenu;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

final readonly class DiscMenuSessionView
{
    public function __construct(
        public Uuid $id,
        public Uuid $ownerId,
        public PublicId $videoPublicId,
        public DiscMenuStatus $status,
        public int $revision,
        public DiscMenuState $state,
    ) {
    }
}
