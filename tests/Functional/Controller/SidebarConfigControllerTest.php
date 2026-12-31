<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Tests\Functional\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Functional tests for sidebar configuration management.
 *
 * Covers SidebarConfigController:
 *   GET    /api/user/sidebar-config/{mediaType}   get (defaults if no custom config)
 *   PUT    /api/user/sidebar-config/{mediaType}   update
 *   DELETE /api/user/sidebar-config/{mediaType}   reset to defaults (returns 200, not 204)
 *
 * Valid media types: music, movies, tv, podcasts, concerts, ebooks, audiobooks.
 */
final class SidebarConfigControllerTest extends TestCase
{
    private const array YOURS = ['Party rooms' => '/party/rooms', 'Downloads' => '/downloads'];

    // ---------------------------------------------------------------
    // GET /{mediaType}
    // ---------------------------------------------------------------

    public function testGetRequiresAuthentication(): void
    {
        $response = $this->anonymousRequest('GET', '/api/user/sidebar-config/music');

        $this->assertJsonResponse($response, 401);
    }

    public function testGetReturnsDefaultConfigForNewUser(): void
    {
        $user = $this->createTestUser();

        $data = $this->assertJsonResponse(
            $this->authenticatedRequest('GET', '/api/user/sidebar-config/music', $user),
            200,
            'data',
        );

        $this->assertSame('music', $data['data']['mediaType']);
        $this->assertIsArray($data['data']['sections']);
        $this->assertNotEmpty($data['data']['sections']);
    }

    /** @return iterable<string, array{string, array<string, array<string, string>>}> */
    public static function defaultDestinations(): iterable
    {
        yield 'music' => ['music', [
            'music-quick-jump' => ['Home' => '/music', 'Browse' => '/music/browse'],
            'music-library' => [
                'Albums' => '/music/albums',
                'Artists' => '/music/artists',
                'Songs' => '/music/songs',
                'Genres' => '/music/genres',
            ],
            'music-collections' => ['Playlists' => '/music/playlists', 'Favorites' => '/music/favorites'],
            'music-discover' => ['Radio' => '/music/radio'],
            'music-yours' => self::YOURS,
        ]];
        yield 'movies' => ['movies', [
            'movies-quick-jump' => ['Home' => '/movies', 'Browse' => '/movies/browse'],
            'movies-library' => [
                'All Movies' => '/movies/browse',
                'People' => '/movies/people',
                'Directors' => '/movies/directors',
                'Genres' => '/movies/genres',
            ],
            'movies-collections' => ['Collections' => '/movies/collections', 'Favorites' => '/movies/favorites'],
            'movies-discover' => ['Recently Watched' => '/movies/recent'],
            'movies-yours' => self::YOURS,
        ]];
        yield 'tv without favorites' => ['tv', [
            'tv-quick-jump' => ['Home' => '/tv', 'Browse' => '/tv/browse'],
            'tv-library' => ['Shows' => '/tv/shows'],
            'tv-yours' => self::YOURS,
        ]];
        yield 'podcasts' => ['podcasts', [
            'podcasts-quick-jump' => ['Home' => '/podcasts'],
            'podcasts-library' => ['All Shows' => '/podcasts/shows'],
            'podcasts-yours' => self::YOURS,
        ]];
        yield 'concerts' => ['concerts', ['concerts-quick-jump' => ['Home' => '/concerts'], 'concerts-yours' => self::YOURS]];
        yield 'ebooks' => ['ebooks', [
            'ebooks-quick-jump' => ['Home' => '/reading'],
            'ebooks-library' => ['All Titles' => '/reading/publications', 'Books' => '/reading/books', 'Bookmarks' => '/reading/bookmarks'],
            'ebooks-yours' => self::YOURS,
        ]];
        yield 'audiobooks' => ['audiobooks', [
            'audiobooks-quick-jump' => ['Home' => '/audiobooks'],
            'audiobooks-library' => [
                'All Audiobooks' => '/audiobooks/books',
                'Authors' => '/audiobooks/authors',
                'Series' => '/audiobooks/series',
            ],
            'audiobooks-yours' => self::YOURS,
        ]];
    }

    /** @param array<string, array<string, string>> $expected */
    #[DataProvider('defaultDestinations')]
    public function testDefaultsLinkToTheirDestinations(string $mediaType, array $expected): void
    {
        $user = $this->createTestUser();
        $body = $this->assertJsonResponse(
            $this->authenticatedRequest('GET', '/api/user/sidebar-config/' . $mediaType, $user),
            200,
            'data',
        );
        $links = [];
        foreach ($body['data']['sections'] as $section) {
            foreach ($section['items'] as $item) {
                $links[$section['id']][$item['label']] = $item['config']['route'];
            }
        }

        self::assertSame($expected, $links);
    }

    public function testGetWithInvalidMediaTypeReturns422(): void
    {
        $user = $this->createTestUser();

        $response = $this->authenticatedRequest('GET', '/api/user/sidebar-config/bogus', $user);

        $this->assertJsonResponse($response, 422);
    }

    public function testGetAcceptsEveryValidMediaType(): void
    {
        $user = $this->createTestUser();

        foreach (['music', 'movies', 'tv', 'podcasts', 'concerts', 'ebooks', 'audiobooks'] as $mediaType) {
            $response = $this->authenticatedRequest('GET', '/api/user/sidebar-config/' . $mediaType, $user);
            $this->assertSame(200, $response->getStatusCode(), "Media type '{$mediaType}' should be accepted.");
        }
    }

    // ---------------------------------------------------------------
    // PUT /{mediaType}
    // ---------------------------------------------------------------

    public function testUpdateRequiresAuthentication(): void
    {
        $response = $this->anonymousRequest('PUT', '/api/user/sidebar-config/music', [
            'sections' => [],
        ]);

        $this->assertJsonResponse($response, 401);
    }

    public function testUpdateWithInvalidMediaTypeReturns422(): void
    {
        $user = $this->createTestUser();

        $response = $this->authenticatedRequest('PUT', '/api/user/sidebar-config/bogus', $user, [
            'sections' => [],
        ]);

        $this->assertJsonResponse($response, 422);
    }

    public function testUpdatePersistsCustomConfig(): void
    {
        $user = $this->createTestUser();
        $sections = [
            [
                'id' => 'music-quick-jump',
                'label' => 'Quick Jump',
                'type' => 'navigation',
                'items' => [
                    ['id' => 'music-home', 'type' => 'page_link', 'label' => 'Home', 'icon' => 'home'],
                ],
            ],
        ];

        $data = $this->assertJsonResponse(
            $this->authenticatedRequest('PUT', '/api/user/sidebar-config/music', $user, ['sections' => $sections]),
            200,
            'data',
        );

        $this->assertSame('music', $data['data']['mediaType']);
        $this->assertNotEmpty($data['data']['sections']);
    }

    public function testASavedLayoutKeepsItsSectionsTheirOrderAndAnEmptyOne(): void
    {
        $user = $this->createTestUser();
        $item = static fn (string $id): array => ['id' => $id, 'type' => 'page_link', 'label' => $id, 'icon' => 'home', 'config' => ['route' => '/music']];
        $sections = [
            ['id' => 'music-library', 'label' => 'My library', 'type' => 'navigation', 'items' => [$item('music-albums'), $item('page_link-1')]],
            ['id' => 'music-quick-jump', 'label' => 'Quick Jump', 'type' => 'navigation', 'items' => [$item('music-home')]],
            ['id' => 'music-yours', 'label' => 'Yours', 'type' => 'navigation', 'items' => []],
        ];

        // The second save updates the row that the first one adds.
        $this->assertJsonResponse($this->authenticatedRequest('PUT', '/api/user/sidebar-config/music', $user, ['sections' => array_reverse($sections)]), 200, 'data');
        $saved = $this->assertJsonResponse($this->authenticatedRequest('PUT', '/api/user/sidebar-config/music', $user, ['sections' => $sections]), 200, 'data');
        self::assertSame($sections, $saved['data']['sections']);

        $read = $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/user/sidebar-config/music', $user), 200, 'data');
        self::assertEquals($sections, $read['data']['sections']);
    }

    public function testASectionSentWithItemsAloneGetsWhatTheAnswerRequires(): void
    {
        $item = ['id' => 'music-home', 'type' => 'page_link', 'label' => 'Home', 'icon' => 'home', 'config' => ['route' => '/music']];

        $saved = $this->assertJsonResponse(
            $this->authenticatedRequest('PUT', '/api/user/sidebar-config/music', $this->createTestUser(), ['sections' => [['items' => [$item]], ['id' => null, 'label' => 'Mine']]]),
            200,
            'data',
        );

        self::assertSame([
            ['id' => 'music-section-1', 'label' => '', 'type' => 'navigation', 'items' => [$item]],
            ['id' => 'music-section-2', 'label' => 'Mine', 'type' => 'navigation', 'items' => []],
        ], $saved['data']['sections']);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function refusedLayouts(): iterable
    {
        yield 'item that is not an object' => [['sections' => [['id' => 's', 'items' => ['home']]]]];
        yield 'item id that is a list' => [['sections' => [['id' => 's', 'items' => [['id' => [], 'type' => 'page_link', 'label' => 'Home', 'icon' => 'home']]]]]];
        yield 'section id that is a list' => [['sections' => [['id' => [], 'items' => []]]]];
        yield 'sections that are a string' => [['sections' => 'music']];
        yield '101 sections' => [['sections' => array_fill(0, 101, ['id' => 's', 'items' => []])]];
        yield 'layout over 16 KiB' => [['sections' => [['id' => 's', 'label' => str_repeat('l', 16384), 'items' => []]]]];
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('refusedLayouts')]
    public function testALayoutOutsideItsBoundsIsRefusedAndTheDefaultsRemain(array $body): void
    {
        $user = $this->createTestUser();

        $this->assertJsonResponse($this->authenticatedRequest('PUT', '/api/user/sidebar-config/music', $user, $body), 422, 'error');
        $this->assertSame(0, (int) $this->entityManager->getConnection()->fetchOne(
            'SELECT count(*) FROM user_sidebar_configs WHERE user_id = ?',
            [$user->getId()->toString()],
        ));
    }

    // ---------------------------------------------------------------
    // DELETE /{mediaType}
    // ---------------------------------------------------------------

    public function testDeleteRequiresAuthentication(): void
    {
        $response = $this->anonymousRequest('DELETE', '/api/user/sidebar-config/music');

        $this->assertJsonResponse($response, 401);
    }

    public function testDeleteResetsToDefaultsAndReturns200(): void
    {
        // DELETE returns 200 with fresh defaults (not 204 as the OpenAPI doc states).
        $user = $this->createTestUser();

        // Set a custom config first.
        $this->authenticatedRequest('PUT', '/api/user/sidebar-config/music', $user, [
            'sections' => [
                [
                    'id' => 'music-quick-jump',
                    'label' => 'Quick Jump',
                    'type' => 'navigation',
                    'items' => [
                        ['id' => 'music-home', 'type' => 'page_link', 'label' => 'Home', 'icon' => 'home'],
                    ],
                ],
            ],
        ]);

        $data = $this->assertJsonResponse(
            $this->authenticatedRequest('DELETE', '/api/user/sidebar-config/music', $user),
            200,
            'data',
        );

        $this->assertSame('music', $data['data']['mediaType']);
        $this->assertNotEmpty($data['data']['sections'], 'Reset must return default sections.');
    }

    public function testDeleteWithInvalidMediaTypeReturns422(): void
    {
        $user = $this->createTestUser();

        $response = $this->authenticatedRequest('DELETE', '/api/user/sidebar-config/bogus', $user);

        $this->assertJsonResponse($response, 422);
    }
}
