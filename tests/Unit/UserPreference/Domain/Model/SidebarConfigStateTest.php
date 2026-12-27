<?php

declare(strict_types=1);

namespace App\Tests\Unit\UserPreference\Domain\Model;

use App\Shared\Domain\Model\Uuid;
use App\UserPreference\Domain\Model\SidebarConfigState;
use App\UserPreference\Domain\Model\SidebarItem;
use App\UserPreference\Domain\Model\SidebarSection;
use App\UserPreference\Domain\ValueObject\SidebarItemType;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class SidebarConfigStateTest extends TestCase
{
    public function testConstructorAssignsAllPublicProperties(): void
    {
        $id = Uuid::v4();
        $userId = Uuid::v4();
        $sections = [new SidebarSection('music-library', 'Library', [new SidebarItem('home', SidebarItemType::PageLink, 'Home', 'home')])];
        $createdAt = new DateTimeImmutable('2026-01-01T00:00:00+00:00');
        $updatedAt = new DateTimeImmutable('2026-06-13T00:00:00+00:00');

        $state = new SidebarConfigState(
            id: $id,
            userId: $userId,
            mediaType: 'music',
            sections: $sections,
            createdAt: $createdAt,
            updatedAt: $updatedAt,
        );

        $this->assertTrue($state->id->equals($id));
        $this->assertTrue($state->userId->equals($userId));
        $this->assertSame('music', $state->mediaType);
        $this->assertSame($sections, $state->sections);
        $this->assertSame($createdAt, $state->createdAt);
        $this->assertSame($updatedAt, $state->updatedAt);
    }

    public function testSectionsAcceptsEmptyArray(): void
    {
        $state = $this->buildState([]);

        $this->assertSame([], $state->sections);
    }

    public function testPropertiesAreMutable(): void
    {
        $state = $this->buildState([]);

        $newSections = [new SidebarSection('music-library', 'Library', [new SidebarItem('queue', SidebarItemType::PanelAction, 'Queue', 'list')])];
        $newUpdatedAt = new DateTimeImmutable('2026-06-13T12:00:00+00:00');

        $state->sections = $newSections;
        $state->updatedAt = $newUpdatedAt;

        $this->assertSame($newSections, $state->sections);
        $this->assertSame($newUpdatedAt, $state->updatedAt);
    }

    /**
     * @param list<SidebarSection> $sections
     */
    private function buildState(array $sections): SidebarConfigState
    {
        return new SidebarConfigState(
            id: Uuid::v4(),
            userId: Uuid::v4(),
            mediaType: 'music',
            sections: $sections,
            createdAt: new DateTimeImmutable('2026-01-01T00:00:00+00:00'),
            updatedAt: new DateTimeImmutable('2026-06-13T00:00:00+00:00'),
        );
    }
}
