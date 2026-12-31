<?php

declare(strict_types=1);

namespace App\Tests\Unit\UserPreference\Infrastructure;

use App\Shared\Domain\Model\Uuid;
use App\UserPreference\Domain\Model\SidebarItem;
use App\UserPreference\Domain\Repository\SidebarConfigRepositoryInterface;
use App\UserPreference\Infrastructure\SidebarConfigAdapter;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class SidebarConfigAdapterTest extends TestCase
{
    /** The icon rail shows nothing else of an entry. */
    #[TestWith(['music'])]
    #[TestWith(['movies'])]
    #[TestWith(['tv'])]
    #[TestWith(['podcasts'])]
    #[TestWith(['concerts'])]
    #[TestWith(['ebooks'])]
    #[TestWith(['audiobooks'])]
    public function testNoTwoDefaultEntriesOfAMediaTypeHaveTheSameIcon(string $mediaType): void
    {
        $adapter = new SidebarConfigAdapter($this->createStub(SidebarConfigRepositoryInterface::class));
        $icons = [];
        foreach ($adapter->getConfigOrDefault(Uuid::generate(), $mediaType)->getSections() as $section) {
            $icons = [...$icons, ...array_map(static fn (SidebarItem $item): string => $item->icon, $section->items)];
        }

        self::assertNotEmpty($icons);
        self::assertSame(array_unique($icons), $icons);
    }
}
