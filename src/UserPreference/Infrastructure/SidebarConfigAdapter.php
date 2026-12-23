<?php

declare(strict_types=1);

namespace App\UserPreference\Infrastructure;

use App\Shared\Domain\Model\Uuid;
use App\UserPreference\Application\Port\SidebarConfigPortInterface;
use App\UserPreference\Domain\Model\SidebarConfig;
use App\UserPreference\Domain\Model\SidebarItem;
use App\UserPreference\Domain\Repository\SidebarConfigRepositoryInterface;

final class SidebarConfigAdapter implements SidebarConfigPortInterface
{
    /**
     * The default items by media type, in the order of the sections that the controller groups them into.
     *
     * @var array<string, array<int, array{id: string, type: string, label: string, icon: string, config: array<string, mixed>}>>
     */
    private const DEFAULT_ITEMS = [
        'music' => [
            ['id' => 'music-home', 'type' => 'page_link', 'label' => 'Home', 'icon' => 'home', 'config' => ['route' => '/music']],
            ['id' => 'music-browse', 'type' => 'page_link', 'label' => 'Browse', 'icon' => 'disc', 'config' => ['route' => '/music/browse']],
            ['id' => 'music-albums', 'type' => 'page_link', 'label' => 'Albums', 'icon' => 'disc', 'config' => ['route' => '/music/albums']],
            ['id' => 'music-artists', 'type' => 'page_link', 'label' => 'Artists', 'icon' => 'mic-2', 'config' => ['route' => '/music/artists']],
            ['id' => 'music-songs', 'type' => 'page_link', 'label' => 'Songs', 'icon' => 'music', 'config' => ['route' => '/music/songs']],
            ['id' => 'music-genres', 'type' => 'page_link', 'label' => 'Genres', 'icon' => 'tag', 'config' => ['route' => '/music/genres']],
            ['id' => 'music-playlists', 'type' => 'page_link', 'label' => 'Playlists', 'icon' => 'list-music', 'config' => ['route' => '/music/playlists']],
            ['id' => 'music-favorites', 'type' => 'page_link', 'label' => 'Favorites', 'icon' => 'star', 'config' => ['route' => '/music/favorites']],
            ['id' => 'music-radio', 'type' => 'page_link', 'label' => 'Radio', 'icon' => 'radio', 'config' => ['route' => '/music/radio']],
        ],
        'movies' => [
            ['id' => 'movies-home', 'type' => 'page_link', 'label' => 'Home', 'icon' => 'home', 'config' => ['route' => '/movies']],
            ['id' => 'movies-browse', 'type' => 'page_link', 'label' => 'Browse', 'icon' => 'disc', 'config' => ['route' => '/movies/browse']],
            ['id' => 'movies-items', 'type' => 'page_link', 'label' => 'All Movies', 'icon' => 'disc', 'config' => ['route' => '/movies/browse']],
            ['id' => 'movies-people', 'type' => 'page_link', 'label' => 'People', 'icon' => 'mic-2', 'config' => ['route' => '/movies/people']],
            ['id' => 'movies-directors', 'type' => 'page_link', 'label' => 'Directors', 'icon' => 'mic-2', 'config' => ['route' => '/movies/directors']],
            ['id' => 'movies-genres', 'type' => 'page_link', 'label' => 'Genres', 'icon' => 'tag', 'config' => ['route' => '/movies/genres']],
            ['id' => 'movies-collections-page', 'type' => 'page_link', 'label' => 'Collections', 'icon' => 'list-music', 'config' => ['route' => '/movies/collections']],
            ['id' => 'movies-favorites', 'type' => 'page_link', 'label' => 'Favorites', 'icon' => 'star', 'config' => ['route' => '/movies/favorites']],
            ['id' => 'movies-recently-watched', 'type' => 'page_link', 'label' => 'Recently Watched', 'icon' => 'clock', 'config' => ['route' => '/movies/recent']],
        ],
        'tv' => [
            ['id' => 'tv-home', 'type' => 'page_link', 'label' => 'Home', 'icon' => 'home', 'config' => ['route' => '/tv']],
            ['id' => 'tv-browse', 'type' => 'page_link', 'label' => 'Browse', 'icon' => 'disc', 'config' => ['route' => '/tv/browse']],
            ['id' => 'tv-shows', 'type' => 'page_link', 'label' => 'Shows', 'icon' => 'disc', 'config' => ['route' => '/tv/shows']],
        ],
        'podcasts' => [
            ['id' => 'podcasts-home', 'type' => 'page_link', 'label' => 'Home', 'icon' => 'home', 'config' => ['route' => '/podcasts']],
        ],
        'concerts' => [
            ['id' => 'concerts-home', 'type' => 'page_link', 'label' => 'Home', 'icon' => 'home', 'config' => ['route' => '/concerts']],
        ],
        'ebooks' => [
            ['id' => 'ebooks-home', 'type' => 'page_link', 'label' => 'Home', 'icon' => 'home', 'config' => ['route' => '/ebooks']],
        ],
    ];

    public function __construct(
        private readonly SidebarConfigRepositoryInterface $repository,
    ) {
    }

    public function getConfig(Uuid $userId, string $mediaType): ?SidebarConfig
    {
        return $this->repository->findByUserAndMediaType($userId, $mediaType);
    }

    public function getConfigOrDefault(Uuid $userId, string $mediaType): SidebarConfig
    {
        $config = $this->repository->findByUserAndMediaType($userId, $mediaType);

        if ($config !== null) {
            return $config;
        }

        $items = array_map(
            fn (array $data) => SidebarItem::fromArray($data),
            self::DEFAULT_ITEMS[$mediaType] ?? [],
        );

        return SidebarConfig::create($userId, $mediaType, $items);
    }

    public function updateConfig(Uuid $userId, string $mediaType, array $sections): SidebarConfig
    {
        $items = $this->flattenSections($sections);

        $existing = $this->repository->findByUserAndMediaType($userId, $mediaType);

        if ($existing !== null) {
            $existing->updateItems($items);
            $this->repository->save($existing);

            return $existing;
        }

        $config = SidebarConfig::create($userId, $mediaType, $items);
        $this->repository->save($config);

        return $config;
    }

    public function deleteConfig(Uuid $userId, string $mediaType): void
    {
        $config = $this->repository->findByUserAndMediaType($userId, $mediaType);

        if ($config !== null) {
            $this->repository->delete($config);
        }
    }

    /**
     * Flatten a sections array into a flat list of SidebarItems.
     * Each section has: { id, label, type, items: [...] }
     *
     * @param array<int, array<string, mixed>> $sections
     * @return SidebarItem[]
     */
    private function flattenSections(array $sections): array
    {
        $items = [];

        foreach ($sections as $section) {
            $sectionItems = $section['items'] ?? [];
            foreach ($sectionItems as $itemData) {
                $items[] = SidebarItem::fromArray($itemData);
            }
        }

        return $items;
    }
}
