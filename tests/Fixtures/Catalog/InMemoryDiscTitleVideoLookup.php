<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Catalog;

use App\Catalog\Application\Port\DiscTitleSource;
use App\Catalog\Application\Port\DiscTitleVideoLookupInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

/** Answers for the disc titles a test declares and treats every other Video as a file's. */
final class InMemoryDiscTitleVideoLookup implements DiscTitleVideoLookupInterface
{
    /** @var array<string, DiscTitleSource> */
    private array $sources = [];

    public function add(DiscTitleSource $source): void
    {
        $this->sources[$source->videoPublicId->toString()] = $source;
    }

    public function discSourceForVideo(PublicId $videoPublicId): ?DiscTitleSource
    {
        return $this->sources[$videoPublicId->toString()] ?? null;
    }

    public function videoForTitle(Uuid $backupId, string $titleKey): ?DiscTitleSource
    {
        foreach ($this->sources as $source) {
            if ($source->backupId->equals($backupId) && $source->titleKey === $titleKey) {
                return $source;
            }
        }

        return null;
    }
}
