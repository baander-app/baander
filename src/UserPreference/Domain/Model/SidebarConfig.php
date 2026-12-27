<?php

declare(strict_types=1);

namespace App\UserPreference\Domain\Model;

use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use InvalidArgumentException;

final class SidebarConfig
{
    private function __construct(
        private SidebarConfigState $state,
    ) {
    }

    /**
     * Create a new sidebar config for a user and media type.
     *
     * @param list<SidebarSection> $sections
     */
    public static function create(Uuid $userId, string $mediaType, array $sections = []): self
    {
        self::requireLabels($sections);

        $now = new DateTimeImmutable();

        return new self(new SidebarConfigState(
            id: Uuid::generate(),
            userId: $userId,
            mediaType: $mediaType,
            sections: $sections,
            createdAt: $now,
            updatedAt: $now,
        ));
    }

    public static function reconstitute(SidebarConfigState $state): self
    {
        return new self($state);
    }

    /** @param list<SidebarSection> $sections */
    public function replaceSections(array $sections): void
    {
        self::requireLabels($sections);

        $this->state->sections = $sections;
        $this->state->updatedAt = new DateTimeImmutable();
    }

    /** @return list<SidebarSection> */
    public function getSections(): array
    {
        return $this->state->sections;
    }

    public function getId(): Uuid
    {
        return $this->state->id;
    }

    public function getUserId(): Uuid
    {
        return $this->state->userId;
    }

    public function getMediaType(): string
    {
        return $this->state->mediaType;
    }

    public function getState(): SidebarConfigState
    {
        return $this->state;
    }

    /** @param list<SidebarSection> $sections */
    private static function requireLabels(array $sections): void
    {
        foreach ($sections as $section) {
            if (array_any($section->items, static fn (SidebarItem $item): bool => trim($item->label) === '')) {
                throw new InvalidArgumentException('Sidebar item label cannot be empty.');
            }
        }
    }
}
