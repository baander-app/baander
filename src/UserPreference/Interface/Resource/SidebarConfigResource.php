<?php

declare(strict_types=1);

namespace App\UserPreference\Interface\Resource;

use App\Shared\Interface\Resource\AbstractResource;
use App\UserPreference\Domain\Model\SidebarConfig;
use App\UserPreference\Domain\Model\SidebarItem;
use OpenApi\Spec as OA;

/** The items of a sidebar, grouped into sections by the convention of their IDs. */
#[OA\Schema(
    type: 'object',
    properties: [
        'mediaType' => new OA\Schema(type: 'string'),
        'sections' => new OA\Schema(
            type: 'array',
            items: new OA\Schema(
                type: 'object',
                properties: [
                    'id' => new OA\Schema(type: 'string'),
                    'label' => new OA\Schema(type: 'string'),
                    'type' => new OA\Schema(type: 'string'),
                    'items' => new OA\Schema(
                        type: 'array',
                        items: new OA\Schema(
                            type: 'object',
                            properties: [
                                'id' => new OA\Schema(type: 'string'),
                                'type' => new OA\Schema(type: 'string'),
                                'label' => new OA\Schema(type: 'string'),
                                'icon' => new OA\Schema(type: 'string'),
                                'config' => new OA\Schema(type: 'object'),
                            ],
                            required: ['id', 'type', 'label', 'icon', 'config'],
                        ),
                    ),
                ],
                required: ['id', 'label', 'type', 'items'],
            ),
        ),
        'updatedAt' => new OA\Schema(type: 'string', format: 'date-time'),
    ],
    required: ['mediaType', 'sections', 'updatedAt'],
    component: 'SidebarConfigResource',
)]
final class SidebarConfigResource extends AbstractResource
{
    /**
     * @return array{mediaType: string, sections: list<array{id: string, label: string, type: string, items: list<array<string, mixed>>}>, updatedAt: string}
     */
    public static function from(mixed $source): array
    {
        assert($source instanceof SidebarConfig);
        $items = array_map(static fn (SidebarItem $item): array => $item->toArray(), $source->getItems());

        return [
            'mediaType' => $source->getMediaType(),
            'sections' => self::groupItemsIntoSections($items, $source->getMediaType()),
            'updatedAt' => $source->getState()->updatedAt->format(\DateTimeInterface::ATOM),
        ];
    }

    /**
     * Group flat items into sections based on ID prefix.
     * Items like "music-home", "music-browse" → section "music-quick-jump".
     * @param array<array-key, array<string, mixed>> $items
     * @return list<array{id: string, label: string, type: string, items: list<array<string, mixed>>}>
     */
    private static function groupItemsIntoSections(array $items, string $mediaType): array
    {
        // If items were saved with sections, they're already structured
        // For flat items from defaults, group by convention
        $sections = [];
        $currentSection = null;
        $currentSectionItems = [];

        foreach ($items as $item) {
            $id = $item['id'] ?? '';
            $section = self::inferSection($id, $mediaType);

            if ($currentSection === null) {
                $currentSection = $section;
            }

            if ($section !== $currentSection) {
                if ($currentSectionItems !== []) {
                    $sections[] = self::makeSection($currentSection, $currentSectionItems);
                }
                $currentSection = $section;
                $currentSectionItems = [];
            }

            $currentSectionItems[] = $item;
        }

        if ($currentSectionItems !== []) {
            $sections[] = self::makeSection($currentSection, $currentSectionItems);
        }

        return $sections;
    }

    private static function inferSection(string $itemId, string $mediaType): string
    {
        // Convention: item IDs like "music-home" map to sections like "music-quick-jump"
        // Use a simple mapping based on known patterns
        return match (true) {
            str_ends_with($itemId, '-home') || str_ends_with($itemId, '-browse') => "{$mediaType}-quick-jump",
            $itemId === 'movies-people' => "{$mediaType}-library",
            $itemId === 'movies-collections-page' => "{$mediaType}-collections",
            str_ends_with($itemId, '-items') || str_ends_with($itemId, '-albums') || str_ends_with($itemId, '-artists') || str_ends_with($itemId, '-songs') || str_ends_with($itemId, '-genres') || str_ends_with($itemId, '-directors') || str_ends_with($itemId, '-shows') || str_ends_with($itemId, '-networks') || str_ends_with($itemId, '-episodes') || str_ends_with($itemId, '-venues') || str_ends_with($itemId, '-authors') || str_ends_with($itemId, '-series') || str_ends_with($itemId, '-books') => "{$mediaType}-library",
            str_ends_with($itemId, '-playlists') || str_ends_with($itemId, '-favorites') || str_ends_with($itemId, '-watchlists') || str_ends_with($itemId, '-subscriptions') || str_ends_with($itemId, '-shelves') || str_ends_with($itemId, '-reading-lists') => "{$mediaType}-collections",
            default => "{$mediaType}-discover",
        };
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return array{id: string, label: string, type: string, items: list<array<string, mixed>>}
     */
    private static function makeSection(string $sectionId, array $items): array
    {
        $label = self::sectionLabel($sectionId);

        return [
            'id' => $sectionId,
            'label' => $label,
            'type' => 'navigation',
            'items' => $items,
        ];
    }

    private static function sectionLabel(string $sectionId): string
    {
        return match (true) {
            str_ends_with($sectionId, '-quick-jump') => 'Quick Jump',
            str_ends_with($sectionId, '-library') => 'Library',
            str_ends_with($sectionId, '-collections') => 'Collections',
            str_ends_with($sectionId, '-discover') => 'Discover',
            default => 'Navigation',
        };
    }
}
