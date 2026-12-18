<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\ValueObject\LibraryReadScope;

interface AudioTrackInventoryPort
{
    /**
     * Null when no authorized source is available.
     * @return list<array{key: string, index: int|null, language: string, title: string, codec: string,
     *     channels: int, isDefault: bool, isCommentary: bool}>|null
     */
    public function tracks(PublicId $id, LibraryReadScope $scope): ?array;
}
