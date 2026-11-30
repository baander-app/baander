<?php

declare(strict_types=1);

namespace App\Activity\Application\Port;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

interface MovieHistoryReadInterface
{
    /** @return list<PublicId> */
    public function candidates(Uuid $member, int $offset, int $limit): array;
}
