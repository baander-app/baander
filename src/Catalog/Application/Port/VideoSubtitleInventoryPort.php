<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

use App\Catalog\Application\Dto\VideoSubtitleAsset;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\ValueObject\LibraryReadScope;

interface VideoSubtitleInventoryPort
{
    /**
     * Null when no authorized source is available.
     * @return list<array{key: string, index: int|null, language: string, title: string, codec: string,
     *     isDefault: bool, isForced: bool, isSdh: bool, isText: bool, sourceKind: string, fontKeys: list<string>, listingRevision: string}>|null
     */
    public function tracks(PublicId $id, LibraryReadScope $scope): ?array;

    public function resolve(PublicId $id, LibraryReadScope $scope, string $key): ?VideoSubtitleAsset;
}
