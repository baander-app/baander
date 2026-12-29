<?php

declare(strict_types=1);

namespace App\Media\Application\Port;

use App\Media\Application\DTO\SpokenSource;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

interface SpokenSourcePortInterface
{
    /**
     * The file for a member who can open its library.
     *
     * @throws PlaybackMediaUnavailable when there is no such file, or the member cannot open its library
     * @throws ConflictException with reason `media_unavailable` when the file is gone, or a symlink on its path leads outside the library
     */
    public function source(Uuid $owner, PublicId $file): SpokenSource;
}
