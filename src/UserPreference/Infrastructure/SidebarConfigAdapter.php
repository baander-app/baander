<?php

declare(strict_types=1);

namespace App\UserPreference\Infrastructure;

use App\Shared\Domain\Model\Uuid;
use App\UserPreference\Application\Port\SidebarConfigPortInterface;
use App\UserPreference\Domain\Model\SidebarConfig;
use App\UserPreference\Domain\Model\SidebarItem;
use App\UserPreference\Domain\Model\SidebarSection;
use App\UserPreference\Domain\Repository\SidebarConfigRepositoryInterface;
use App\UserPreference\Domain\ValueObject\SidebarItemType;

final class SidebarConfigAdapter implements SidebarConfigPortInterface
{
    /** Per media type, the items of each section as `ID => [label, icon, route]`. */
    private const array DEFAULT_SECTIONS = [
        'music' => [
            'Quick Jump' => [
                'home' => ['Home', 'home', '/music'],
                'browse' => ['Browse', 'compass', '/music/browse'],
            ],
            'Library' => [
                'albums' => ['Albums', 'disc', '/music/albums'],
                'artists' => ['Artists', 'user-round', '/music/artists'],
                'songs' => ['Songs', 'audio-lines', '/music/songs'],
                'genres' => ['Genres', 'tag', '/music/genres'],
            ],
            'Collections' => [
                'playlists' => ['Playlists', 'list-music', '/music/playlists'],
                'favorites' => ['Favorites', 'star', '/music/favorites'],
            ],
            'Discover' => [
                'radio' => ['Radio', 'radio', '/music/radio'],
            ],
        ],
        'movies' => [
            'Quick Jump' => [
                'home' => ['Home', 'home', '/movies'],
                'browse' => ['Browse', 'compass', '/movies/browse'],
            ],
            'Library' => [
                'items' => ['All Movies', 'layout-grid', '/movies/browse'],
                'people' => ['People', 'user-round', '/movies/people'],
                'directors' => ['Directors', 'clapperboard', '/movies/directors'],
                'genres' => ['Genres', 'tag', '/movies/genres'],
            ],
            'Collections' => [
                'collections-page' => ['Collections', 'library', '/movies/collections'],
                'favorites' => ['Favorites', 'star', '/movies/favorites'],
            ],
            'Discover' => [
                'recently-watched' => ['Recently Watched', 'clock', '/movies/recent'],
            ],
        ],
        'tv' => [
            'Quick Jump' => [
                'home' => ['Home', 'home', '/tv'],
                'browse' => ['Browse', 'compass', '/tv/browse'],
            ],
            'Library' => [
                'shows' => ['Shows', 'layout-grid', '/tv/shows'],
            ],
        ],
        'podcasts' => [
            'Quick Jump' => [
                'home' => ['Home', 'home', '/podcasts'],
            ],
            'Library' => [
                'shows' => ['All Shows', 'layout-grid', '/podcasts/shows'],
            ],
        ],
        'concerts' => ['Quick Jump' => ['home' => ['Home', 'home', '/concerts']]],
        'ebooks' => [
            'Quick Jump' => [
                'home' => ['Home', 'home', '/reading'],
            ],
            'Library' => [
                'publications' => ['All Titles', 'layout-grid', '/reading/publications'],
                'books' => ['Books', 'book', '/reading/books'],
                'bookmarks' => ['Bookmarks', 'bookmark', '/reading/bookmarks'],
            ],
        ],
        'audiobooks' => [
            'Quick Jump' => [
                'home' => ['Home', 'home', '/audiobooks'],
            ],
            'Library' => [
                'books' => ['All Audiobooks', 'layout-grid', '/audiobooks/books'],
                'authors' => ['Authors', 'user-round', '/audiobooks/authors'],
                'series' => ['Series', 'layers', '/audiobooks/series'],
            ],
        ],
    ];

    /** The last section of every media type. */
    private const array YOURS = [
        'parties' => ['Party rooms', 'users', '/party/rooms'],
        'downloads' => ['Downloads', 'download', '/downloads'],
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

        return SidebarConfig::create($userId, $mediaType, self::defaultSections($mediaType));
    }

    public function updateConfig(Uuid $userId, string $mediaType, array $sections): SidebarConfig
    {
        $sections = array_values($sections);
        $sections = array_map(
            static fn (array $section, int $index): SidebarSection => SidebarSection::fromArray(['id' => $section['id'] ?? "{$mediaType}-section-" . ($index + 1)] + $section),
            $sections,
            array_keys($sections),
        );
        $config = $this->repository->findByUserAndMediaType($userId, $mediaType);

        if ($config === null) {
            $config = SidebarConfig::create($userId, $mediaType, $sections);
        } else {
            $config->replaceSections($sections);
        }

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

    /** @return list<SidebarSection> */
    private static function defaultSections(string $mediaType): array
    {
        $sections = [];
        foreach ([...self::DEFAULT_SECTIONS[$mediaType] ?? [], 'Yours' => self::YOURS] as $label => $entries) {
            $items = [];
            foreach ($entries as $id => [$name, $icon, $route]) {
                $items[] = new SidebarItem("{$mediaType}-{$id}", SidebarItemType::PageLink, $name, $icon, ['route' => $route]);
            }
            $sections[] = new SidebarSection($mediaType . '-' . strtolower(strtr($label, ' ', '-')), $label, $items);
        }

        return $sections;
    }
}
