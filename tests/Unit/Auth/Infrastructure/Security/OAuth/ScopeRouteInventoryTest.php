<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth\Infrastructure\Security\OAuth;

use App\Auth\Infrastructure\Security\OAuth\ScopeRouteMap;
use App\Auth\Infrastructure\Security\UnverifiedAccountListener;
use App\Catalog\Interface\Controller\GenreController;
use App\Tests\Support\AdminCliParity\AdminRouteClassifier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Routing\AttributeRouteControllerLoader;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Config\Loader\DelegatingLoader;
use Symfony\Component\Config\Loader\LoaderResolver;
use Symfony\Component\Routing\Loader\AttributeDirectoryLoader;
use Symfony\Component\Routing\Loader\AttributeFileLoader;
use Symfony\Component\Routing\Loader\Psr4DirectoryLoader;
use Symfony\Component\Routing\Loader\YamlFileLoader;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * Every route is public, reachable by every token, first-party only, or reachable with named
 * scopes, and a route a delegated token may reach never requires an admin role. A new route fails here until it
 * is classified in ScopeRouteMap, so a delegated token cannot reach it by omission. Every
 * route an unverified account may reach exists and is listed once.
 *
 * The routes come from `config/routes.yaml` through the routing component's own loaders;
 * compiling the container would exceed the unit suite's memory budget.
 */
final class ScopeRouteInventoryTest extends TestCase
{
    private const array KNOWN_SCOPES = ['profile', 'email', 'library', 'playlist', 'preferences', 'live'];

    private static RouteCollection $routes;
    private static AdminRouteClassifier $classifier;

    public static function setUpBeforeClass(): void
    {
        $projectDir = dirname(__DIR__, 6);
        $locator = new FileLocator([$projectDir . '/config']);
        $classLoader = new AttributeRouteControllerLoader('prod');
        $loader = new DelegatingLoader(new LoaderResolver([
            new YamlFileLoader($locator, 'prod'),
            $classLoader,
            new AttributeDirectoryLoader($locator, $classLoader),
            new AttributeFileLoader($locator, $classLoader),
            new Psr4DirectoryLoader($locator),
        ]));
        $routes = $loader->load('routes.yaml');
        self::assertInstanceOf(RouteCollection::class, $routes);
        self::$routes = $routes;
        self::$classifier = AdminRouteClassifier::fromSecurityConfig($projectDir . '/config/packages/security.yaml');
    }

    public function testEveryRouteIsClassifiedOnceAndNoDelegatedRouteRequiresAnAdmin(): void
    {
        self::assertSame([], self::violations(
            self::$routes,
            ScopeRouteMap::PUBLIC_ROUTES,
            ScopeRouteMap::EVERY_TOKEN_ROUTES,
            ScopeRouteMap::FIRST_PARTY_ROUTES,
            ScopeRouteMap::SCOPED_ROUTES,
        ));
    }

    /** @return iterable<string, array{string, list<string>, bool}> */
    public static function delegatedReach(): iterable
    {
        $every = ['profile', 'email', 'library', 'playlist', 'preferences', 'live'];
        yield 'player preferences with preferences' => ['player_preferences_update', ['preferences'], true];
        yield 'player preferences with library alone' => ['player_preferences_update', ['library'], false];
        yield 'audio preferences with preferences' => ['audio_preferences_index', ['preferences'], true];
        yield 'equalizer profiles with preferences' => ['eq_profiles_activate', ['preferences'], true];
        yield 'equalizer output assignments with preferences' => ['eq_output_assignments_create', ['preferences'], true];
        yield 'series subtitle choice with preferences' => ['subtitle_preferences_save', ['preferences'], true];
        yield 'series audio choice with preferences' => ['audio_track_preferences_save', ['preferences'], true];
        yield 'series audio choice with library alone' => ['audio_track_preferences_save', ['library'], false];
        yield 'user settings with preferences' => ['user_settings_set', ['preferences'], true];
        yield 'theme with preferences' => ['theme_mood_update', ['preferences'], false];
        yield 'WebSocket ticket with live' => ['auth_websocket_ticket', ['live'], true];
        yield 'WebSocket ticket without live' => ['auth_websocket_ticket', ['profile', 'library', 'playlist', 'preferences'], false];
        yield 'own revocation without scopes' => ['oauth_revoke', [], true];
        yield 'password change with every scope' => ['auth_me_password', $every, false];
        yield 'passkey registration with every scope' => ['passkey_register', $every, false];
        yield 'account deletion with every scope' => ['admin_users_delete', $every, false];
        yield 'user administration with every scope' => ['admin_users_list', $every, false];
    }

    /** @param list<string> $scopes */
    #[DataProvider('delegatedReach')]
    public function testADelegatedTokenReachesARouteOnlyThroughItsScopes(string $route, array $scopes, bool $reaches): void
    {
        self::assertSame($reaches, ScopeRouteMap::allowsDelegated($route, $scopes));
    }

    public function testTheInventoryCoversTheApi(): void
    {
        $api = array_filter(self::$routes->all(), static fn (Route $route): bool => str_starts_with($route->getPath(), '/api/'));

        self::assertGreaterThan(300, count($api), 'The router lost most API routes; the loader no longer reads the controllers.');
    }

    public function testANewRouteFailsUntilItIsClassified(): void
    {
        $routes = clone self::$routes;
        $routes->add('album_relabel', new Route('/api/albums/{publicId}/relabel', methods: ['POST']));

        self::assertSame(
            ['Route "album_relabel" is not classified.'],
            self::violations($routes, ScopeRouteMap::PUBLIC_ROUTES, ScopeRouteMap::EVERY_TOKEN_ROUTES, ScopeRouteMap::FIRST_PARTY_ROUTES, ScopeRouteMap::SCOPED_ROUTES),
        );
    }

    public function testAnAdminRouteMappedToAScopeFails(): void
    {
        $firstParty = array_values(array_diff(ScopeRouteMap::FIRST_PARTY_ROUTES, ['genre_store', 'admin_users_list', 'admin_users_delete']));
        $everyToken = [...ScopeRouteMap::EVERY_TOKEN_ROUTES, 'admin_users_delete'];
        $scoped = [...ScopeRouteMap::SCOPED_ROUTES, 'genre_store' => ['library'], 'admin_users_list' => ['library']];

        self::assertSame([
            'Route "admin_users_list" requires an admin role and must be first-party only.',
            'Route "admin_users_delete" requires an admin role and must be first-party only.',
            'Route "genre_store" requires an admin role and must be first-party only.',
        ], self::violations(self::$routes, ScopeRouteMap::PUBLIC_ROUTES, $everyToken, $firstParty, $scoped));
        self::assertSame(GenreController::class . '::store', self::$routes->get('genre_store')?->getDefault('_controller'));
    }

    public function testAStaleOrDoubleEntryOrAnUnknownScopeFails(): void
    {
        $scoped = [...ScopeRouteMap::SCOPED_ROUTES, 'album_relabel' => ['library'], 'auth_me' => ['profile', 'admin']];

        self::assertSame([
            'Route "auth_me" names unknown scopes: admin.',
            'Route "auth_login_login" is classified more than once.',
            'Classified route "album_relabel" does not exist.',
        ], self::violations(self::$routes, [...ScopeRouteMap::PUBLIC_ROUTES], ScopeRouteMap::EVERY_TOKEN_ROUTES, [...ScopeRouteMap::FIRST_PARTY_ROUTES, 'auth_login_login'], $scoped));
    }

    public function testEveryRouteAnUnverifiedAccountReachesExistsOnce(): void
    {
        self::assertSame([], self::unverifiedRouteViolations(self::$routes, UnverifiedAccountListener::ROUTES));
    }

    public function testARemovedOrRepeatedRouteOfAnUnverifiedAccountFails(): void
    {
        $routes = clone self::$routes;
        $routes->remove('auth_me_email');

        self::assertSame([
            'Route "auth_refresh" is listed more than once for unverified accounts.',
            'Route "auth_me_email" for unverified accounts does not exist.',
        ], self::unverifiedRouteViolations($routes, [...UnverifiedAccountListener::ROUTES, 'auth_refresh']));
    }

    /**
     * @param list<string> $allowed
     *
     * @return list<string>
     */
    private static function unverifiedRouteViolations(RouteCollection $routes, array $allowed): array
    {
        $violations = [];
        foreach (array_filter(array_count_values($allowed), static fn (int $count): bool => $count > 1) |> array_keys(...) as $name) {
            $violations[] = sprintf('Route "%s" is listed more than once for unverified accounts.', $name);
        }
        $routeNames = array_keys($routes->all());
        foreach (array_diff($allowed, $routeNames) as $name) {
            $violations[] = sprintf('Route "%s" for unverified accounts does not exist.', $name);
        }

        return $violations;
    }

    /**
     * @param list<string> $public
     * @param list<string> $everyToken
     * @param list<string> $firstParty
     * @param array<string, list<string>> $scoped
     *
     * @return list<string>
     */
    private static function violations(RouteCollection $routes, array $public, array $everyToken, array $firstParty, array $scoped): array
    {
        $violations = [];
        foreach ($scoped as $name => $scopes) {
            $unknown = array_diff($scopes, self::KNOWN_SCOPES);
            if ($scopes === [] || $unknown !== []) {
                $violations[] = sprintf('Route "%s" names unknown scopes: %s.', $name, implode(', ', $unknown));
            }
        }

        $classified = [...$public, ...$everyToken, ...$firstParty, ...array_keys($scoped)];
        foreach (array_filter(array_count_values($classified), static fn (int $count): bool => $count > 1) |> array_keys(...) as $name) {
            $violations[] = sprintf('Route "%s" is classified more than once.', $name);
        }
        $routeNames = array_keys($routes->all());
        foreach (array_diff($classified, $routeNames) as $name) {
            $violations[] = sprintf('Classified route "%s" does not exist.', $name);
        }

        foreach ($routes->all() as $name => $route) {
            if (!in_array($name, $classified, true)) {
                $violations[] = sprintf('Route "%s" is not classified.', $name);
            } elseif (!in_array($name, $firstParty, true) && self::$classifier->isAdminGuarded($route)) {
                $violations[] = sprintf('Route "%s" requires an admin role and must be first-party only.', $name);
            }
        }

        return $violations;
    }
}
