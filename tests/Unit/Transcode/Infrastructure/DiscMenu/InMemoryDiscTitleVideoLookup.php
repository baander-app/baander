<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\DiscMenu;

use App\Catalog\Application\Port\DiscTitleSource;
use App\Catalog\Application\Port\DiscTitleVideoLookupInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

final class InMemoryDiscTitleVideoLookup implements DiscTitleVideoLookupInterface
{
    /** @var list<DiscTitleSource> */
    private array $titles;

    public function __construct(DiscTitleSource ...$titles)
    {
        $this->titles = array_values($titles);
    }

    public function discSourceForVideo(PublicId $videoPublicId): ?DiscTitleSource
    {
        return array_find($this->titles, static fn (DiscTitleSource $title): bool => $title->videoPublicId->equals($videoPublicId));
    }

    public function videoForTitle(Uuid $backupId, string $titleKey): ?DiscTitleSource
    {
        return array_find(
            $this->titles,
            static fn (DiscTitleSource $title): bool => $title->backupId->equals($backupId) && $title->titleKey === $titleKey,
        );
    }
}
