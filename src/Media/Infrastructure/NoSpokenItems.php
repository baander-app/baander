<?php

declare(strict_types=1);

namespace App\Media\Infrastructure;

use App\Media\Application\DTO\SpokenFile;
use App\Media\Application\DTO\SpokenItem;
use App\Media\Application\Port\SpokenItemsInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

/** Stands in until the context that keeps books and episodes answers the port. */
final readonly class NoSpokenItems implements SpokenItemsInterface
{
    public function libraryOf(PublicId $item): ?Uuid
    {
        return null;
    }

    public function item(PublicId $item): ?SpokenItem
    {
        return null;
    }

    public function file(PublicId $file): ?SpokenFile
    {
        return null;
    }
}
