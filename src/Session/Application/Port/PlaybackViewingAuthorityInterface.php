<?php

declare(strict_types=1);

namespace App\Session\Application\Port;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

interface PlaybackViewingAuthorityInterface
{
    public function accepts(Uuid $memberId, string $generation, PublicId $videoId, string $titleKind, PublicId $titleId): bool;
}
