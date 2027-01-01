<?php

declare(strict_types=1);

namespace App\Media\Application\Port;

use App\Media\Application\DTO\SpokenFile;
use App\Media\Application\DTO\SpokenItem;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

/**
 * The books and podcast episodes that can play. The context that keeps them implements this. It says
 * what there is and in which library, not who may listen: the caller compares the library.
 */
interface SpokenItemsInterface
{
    /** The library of an item, asked for at each load, play and seek. */
    public function libraryOf(PublicId $item): ?Uuid;

    /** The item with the files that can play and its chapters, or null when no such item has any. */
    public function item(PublicId $item): ?SpokenItem;

    /** Whether the item has no file here and the server can get it, so that it plays after a while. */
    public function isAwaited(PublicId $item): bool;

    /** One file of an item, asked for at each byte range of its delivery. */
    public function file(PublicId $file): ?SpokenFile;
}
