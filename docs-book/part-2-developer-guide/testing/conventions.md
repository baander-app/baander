# Unit and Functional Conventions

This page collects the conventions, base-class helpers, response shapes, and database transaction rules for Bånder's unit and functional tests.

## Unit Test Conventions

- **Manual object construction** — tests build domain objects directly (e.g., `Album::create(...)`) rather than using factories. Zenstruck Foundry is available but not the default convention.
- **Test file structure** mirrors `src/` — a test for `src/Catalog/Domain/Model/Album.php` lives in `tests/Unit/Catalog/Domain/Model/AlbumTest.php`.
- **No mocks in domain tests** — unit tests exercise real domain logic. Mocks are reserved for infrastructure and external dependencies.
- Use `createStub()` when configuring return values without interaction expectations; use `createMock()` when the test asserts calls. Strict runs treat PHPUnit notices as failures.
- Use `baander.app` or its subdomains for test domains and email addresses. Keep HTTP/DNS mocked or explicitly routed to disposable local services; the project domain does not authorize production traffic. Preserve literal IP cases that test network boundaries. Some inherited fixtures still use other domains; do not copy those examples into new tests.

### Example: Unit Test (Domain Logic)

Unit tests live in `tests/Unit/` and test pure domain logic with no framework or container:

```php
final class AlbumTest extends TestCase
{
    public function testCreateAlbum(): void
    {
        $album = Album::create(
            libraryId: Uuid::generate(),
            title: 'Abbey Road',
            type: 'album',
        );

        $this->assertNotNull($album->getId());
        $this->assertNotNull($album->getPublicId());
        $this->assertSame('Abbey Road', $album->getTitle());
    }

    public function testCreateAlbumWithEmptyTitleThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Album::create(
            libraryId: Uuid::generate(),
            title: '',
            type: 'album',
        );
    }
}
```

### Example: Unit Test (Application Handler)

Application handler tests mock domain interfaces (repositories, ports) but test real orchestration logic:

```php
final class RemoveCollaboratorHandlerTest extends TestCase
{
    public function testACollaboratorIsRemovedAndThePlaylistIsSaved(): void
    {
        $repository = $this->createMock(PlaylistRepositoryInterface::class);
        $users = $this->createMock(PlaylistCollaboratorResolverInterface::class);
        $handler = new RemoveCollaboratorHandler($repository, $users);

        $playlist = Playlist::create('Shared', Uuid::v4());
        $collaboratorId = Uuid::v4();
        $playlist->addCollaborator($collaboratorId);
        $publicId = new PublicId();

        $users->expects($this->once())->method('userId')->with($publicId)->willReturn($collaboratorId);
        $repository->expects($this->once())->method('findByUuid')->with($playlist->getId())->willReturn($playlist);
        $repository->expects($this->once())->method('save')->with($playlist);

        ($handler)(new RemoveCollaboratorCommand($playlist->getId(), $publicId));

        $this->assertFalse($playlist->isCollaborator($collaboratorId));
    }
}
```

## Functional Test Conventions

Functional tests live in `tests/Functional/` and extend `App\Tests\Functional\TestCase`, which provides a `KernelBrowser`, test user factories, and request helpers. DAMA DoctrineTestBundle wraps each test in a database transaction, so tests share a single connection and never pollute each other.

### Base Class: `App\Tests\Functional\TestCase`

| Method | Purpose |
|--------|---------|
| `createTestUser(?string $email, string $name, string $password, bool $verified = false)` | Creates a `ROLE_USER` user with a random email. The address starts unverified; pass `verified: true` for a test that adds a passkey or turns TOTP on, which need a verified address |
| `createAdminUser()` | Creates a `ROLE_ADMIN` user |
| `createSuperAdminUser()` | Creates a `ROLE_SUPER_ADMIN` user |
| `authenticatedRequest(string $method, string $uri, User $user, array $content)` | Sends an HTTP request as the given user. Sets `X-Baander-Test-User-Id` header, which the `TestAuthenticator` picks up to authenticate without a real JWT. |
| `delegatedRequest(string $method, string $uri, User $user, array $scopes, array $content)` | Sends an HTTP request as the given user through a delegated token holding `$scopes`; see below |
| `anonymousRequest(string $method, string $uri, array $content)` | Sends an unauthenticated HTTP request |
| `assertJsonResponse(Response $response, int $expectedStatus, ?string $expectedKey)` | Asserts status code + valid JSON. If `$expectedKey` is set, asserts the key exists in the decoded body. Returns the decoded array. |

Two habits keep the 5,800 tests on this class fast:

- **Passwords:** hash them with `App\Tests\Fixtures\QuickPassword::hash()`. `password_hash()` at its default cost takes about 0.2 seconds for every account. A test of the hashing itself names its own algorithm and cost.
- **Teardown:** call `parent::tearDown()` and leave `ensureKernelShutdown()` out. Symfony's teardown shuts the kernel down, and boots one that is already shut down again before it does.

### Authentication in Tests

Tests do not use real JWT tokens or `loginUser()`. The `TestAuthenticator`, registered in `config/packages/test/security.yaml`, reads the `X-Baander-Test-User-Id` header and returns a `SecurityUser` for that user ID. `authenticatedRequest()` sets the header for you.

A test sends all its requests through one kernel, which keeps a single token storage and never releases it. `App\Auth\Infrastructure\Security\StaleTokenListener` clears that storage when a main request starts, before the firewall runs. An `anonymousRequest()` that follows an `authenticatedRequest()` therefore carries no identity, and a test does not clear the storage itself. A token placed in the storage before a request does not reach the request either. That is the only way `loginUser()` could sign a user in on the stateless `api` firewall, so it has no effect here.

By default the request counts as a first-party token, the kind Bånder's own apps hold, with the user's full roles. To test what a third-party client may do, `delegatedRequest()` adds the `X-Baander-Test-Client-Scopes` header with the token's scopes, separated by spaces. The request then counts as a [delegated token](../development/api-authentication.md#first-party-and-delegated-tokens): the user authenticates with `ROLE_USER` alone, and the scope check answers `403` `insufficient_scope` on every route those scopes do not cover. An empty value models a delegated token with no scopes.

```php
// A token holding only the library scope cannot read the profile
$response = $this->delegatedRequest('GET', '/api/auth/me', $this->createTestUser(), ['library']);
$this->assertJsonResponse($response, 403);
```

Integration tests that mint real access tokens act as the web app, so they issue them to the first-party client: `App\Tests\Fixtures\Auth\FirstPartyOAuthClient::entity()` returns the client registered under `auth.spa_client_id`, creating it when missing, as `app:auth:setup-clients` does. A token minted for any other client is delegated and reaches only what its scopes cover.

```php
// Anonymous request — no auth headers
$response = $this->anonymousRequest('GET', '/api/genres/');
$this->assertJsonResponse($response, 401);

// Authenticated as a regular user
$user = $this->createTestUser();
$response = $this->authenticatedRequest('GET', '/api/genres/', $user);
$this->assertJsonResponse($response, 200);

// Authenticated as admin
$admin = $this->createAdminUser();
$response = $this->authenticatedRequest('POST', '/api/genres/', $admin, [
    'name' => 'Rock',
    'slug' => 'rock',
]);
$this->assertSame(201, $response->getStatusCode());
```

### Response Shape Gotchas

Controllers build responses through helpers that wrap the data differently. Check which one your test expects:

| Method | Shape | When to use |
|--------|-------|-------------|
| `successResponse($data)` | `{"data": {...}}` | Most GET, PATCH, PUT responses |
| `created($data)` | `{...}` (flat, no wrapper) | POST 201 responses — the data is the top-level object |
| `paginatedResponse($p)` | `{"data": [...], "meta": {...}}` | List endpoints with pagination |
| `errorResponse($msg, $status)` | `{"error": {"message": $msg, "code": $status, "details": {...}}}` (`details` omitted when empty) | Error responses |

When asserting on a `created()` response, decode the body directly instead of passing `'data'` as the expected key:

```php
// created() — flat response
$response = $this->authenticatedRequest('POST', '/api/playlists/', $user, ['name' => 'My Playlist']);
$this->assertSame(201, $response->getStatusCode());
$data = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
$this->assertSame('My Playlist', $data['name']);

// successResponse() — wrapped in 'data'
$data = $this->assertJsonResponse(
    $this->authenticatedRequest('PUT', '/api/user/songs/loved/' . $songPublicId, $user),
    200,
    'data',
);
$this->assertTrue($data['data']['favorited']);
```

### PostgreSQL jsonb Float Round-Trip

PostgreSQL `jsonb` stores numbers without type annotations. A whole-number float like `5.0` comes back from the PHP → PostgreSQL → PHP round-trip as integer `5`, which fails an `assertSame(5.0, ...)` assertion. Always use non-whole-number floats in test payloads:

```php
// Bad — survives round-trip as int 5
['volume' => 5.0]

// Good — survives round-trip as float 5.5
['volume' => 5.5]
```

### DAMA Transaction Isolation

The configured DAMA extension wraps each functional test in a transaction and
rolls it back on teardown. This means:

- **No cleanup needed** — inserted rows vanish automatically.
- **Single connection** — all tests share one DB connection within a test run.
- **`$client->disableReboot()`** — the base class calls this to prevent the kernel from rebooting between requests, which would break the transaction.

This shared test connection cannot prove what another connection sees after a
producer commits or rolls back. Production runtime drills use independent
connections and disposable services for that purpose; their fixtures are not
DAMA-wrapped functional tests.

### Tests That Commit

A test that commits, or needs a second connection that sees its rows, takes a schema of
its own with all the application's tables:

```php
$this->schema = FixtureSchema::take('playlist_concurrency');
$connection->executeStatement('SET search_path TO ' . $this->schema . ', public');
```

The first test of a file builds the schema, which takes about 0.6 seconds. Each later
test gets the same one with the rows and sequences of a new build, in less than a
tenth of a second: the rows are deleted, and the migrations' scheduled jobs are inserted
again with fresh times. The helper builds a new schema instead when a test changed a
table, an index, a trigger or a function, ran `ANALYZE`, filled a table past ten pages,
or left a session in a transaction.

- Close every connection in the teardown. A session left in a transaction costs the next
  test two seconds and a new schema.
- Do not drop the schema, and do not rely on its name being new in each test.
- Do not call `FinalSchemaBootstrap::bootstrap()` in a test. `FixtureSchemaConventionTest`
  lists the files that may.

### PGroonga Cleanup in Tests

A test that runs `ANALYZE` or `VACUUM` on a table with a PGroonga index, or calls
`pgroonga_vacuum()`, first calls `PgroongaLeftovers::clear()` earlier in the same
function, method or closure. Called inside a transaction, the helper keeps its locks
until that transaction ends, so they also cover an `ANALYZE` the test runs in it:

```php
PgroongaLeftovers::clear($connection);
$connection->executeStatement('ANALYZE songs');
```

Each of those statements runs PGroonga's cleanup of the search data that dropped
indexes and throwaway schemas leave behind. When two cleanups meet over the same
leftovers, one of them fails, for example with "failed to remove column". The helper
clears the leftovers while it holds locks that autovacuum skips, so the test's own
cleanup finds nothing to collide over. It waits at most 10 seconds for each lock
(`lock_timeout`) and then fails with SQLSTATE 55P03, so a session that holds a table,
such as the test's own uncommitted index build, fails the test instead of stalling the
run. The caller's `lock_timeout` is in force again when the helper returns.

`PgroongaCleanupConventionTest` fails on a cleanup statement that no earlier helper
call in the same function, method or closure precedes, unless the file is on its
reviewed list with an exact count of such statements and a reason. Add a file there only when its cleanups never run or reach no table
with a PGroonga index.

### Example: Functional Test (Full Pattern)

`MemberMusicLoveTest` covers the love routes of `MemberSongLoveController`, `MemberAlbumLoveController` and `MemberArtistLoveController`. Each route answers for the member the request is authenticated as. A set or unset of an item the member cannot see, or that does not exist, answers 404, and every successful answer carries `Cache-Control: private, no-store`. A data provider runs each case once per kind. The helpers build the library and the items as Doctrine entities and grant the member access through `LibraryAccessPortInterface`, and `loves()` counts the rows the requests left in the love table:

```php
final class MemberMusicLoveTest extends TestCase
{
    private const array TABLES = ['songs' => 'song_loves', 'albums' => 'album_loves', 'artists' => 'artist_loves'];

    /** @return iterable<string, array{string}> */
    public static function kinds(): iterable
    {
        foreach (array_keys(self::TABLES) as $kind) {
            yield $kind => [$kind];
        }
    }

    #[DataProvider('kinds')]
    public function testARepeatedSetKeepsOneLoveAndAnUnsetAnswersAlikeWhetherOrNotOneExisted(string $kind): void
    {
        $member = $this->createTestUser();
        $item = $this->item($kind, $this->library($member));
        $key = self::noun($kind) . 'PublicId';

        foreach ([1, 2] as $attempt) {
            self::assertSame([$key => $item, 'favorited' => true], $this->change('PUT', $kind, $member, $item), "Set {$attempt}");
        }
        self::assertSame(1, $this->loves($kind, $member));
        self::assertSame([$item => true], $this->state($kind, $member, [$item]));

        foreach ([1, 2] as $attempt) {
            self::assertSame([$key => $item, 'favorited' => false], $this->change('DELETE', $kind, $member, $item), "Unset {$attempt}");
        }
        self::assertSame(0, $this->loves($kind, $member));
        self::assertSame([$item => false], $this->state($kind, $member, [$item]));
    }

    #[DataProvider('kinds')]
    public function testAnItemTheMemberCannotSeeOrThatDoesNotExistAnswersNotFound(string $kind): void
    {
        $member = $this->createTestUser();
        $hidden = $this->item($kind, $this->library());

        foreach (['PUT', 'DELETE'] as $method) {
            foreach (['hidden' => $hidden, 'unknown' => new PublicId()->toString()] as $case => $item) {
                $response = $this->authenticatedRequest($method, "/api/user/{$kind}/loved/{$item}", $member);
                self::assertSame(404, $response->getStatusCode(), "{$method} of the {$case} item");
            }
        }
        self::assertSame(0, $this->loves($kind, $member));
    }

    // ... the state lookup, list, administrator, artist visibility and delegated-scope cases

    /** @return array<string, mixed> the answer's data */
    private function change(string $method, string $kind, User $member, string $item): array
    {
        $response = $this->authenticatedRequest($method, "/api/user/{$kind}/loved/{$item}", $member);
        self::assertPrivate($response);

        return $this->assertJsonResponse($response, 200, 'data')['data'];
    }

    /** The number of the member's loves of the kind, whether or not the member can see the items. */
    private function loves(string $kind, User $member): int
    {
        return (int) $this->entityManager->getConnection()->fetchOne(
            'SELECT count(*) FROM ' . self::TABLES[$kind] . ' WHERE user_id = ?',
            [$member->getId()->toString()],
        );
    }

    /** A music library, which $member, when given, can read. */
    private function library(?User $member = null): LibraryEntity
    {
        $suffix = random_bytes(4) |> bin2hex(...);
        $library = new LibraryEntity('Music', 'music-' . $suffix, '/media/music-' . $suffix, 'music', 'local');
        $this->entityManager->persist($library);
        $this->entityManager->flush();
        if ($member !== null) {
            $this->service(LibraryAccessPortInterface::class)->grant($member->getId(), $library->getId());
        }

        return $library;
    }

    /**
     * A new item of the kind in the library, on the album "Abbey Road" by "The Beatles", who are
     * credited on it: the song "Something", the album, or the artist. Returns its public ID.
     */
    private function item(string $kind, LibraryEntity $library): string
    {
        $album = new AlbumEntity(new PublicId(), $library, 'Abbey Road', 'album');
        $song = new SongEntity(new PublicId(), $album, 'Something', '/media/' . (new PublicId()->toString()) . '.flac', 1, 'audio/flac');
        $artist = new ArtistEntity(new PublicId(), 'The Beatles');
        foreach ([$album, $song, $artist, new ArtistAlbumEntity($artist, $album, 'primary', 'The Beatles')] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();

        $item = match ($kind) {
            'songs' => $song,
            'albums' => $album,
            'artists' => $artist,
            default => throw new \InvalidArgumentException('No kind ' . $kind),
        };

        return $item->getPublicId()->toString();
    }

    // ... state(), page(), listed(), noun(), assertPrivate() and service()
}
```

## Functional Test Coverage

`tests/Functional/Controller/` contains 74 controller test suites, and `tests/Functional/` contains over 240 suites across bounded contexts, console commands, and infrastructure. The Tests column counts PHPUnit test cases, with each data-provider row counted once. Representative controller suites include:

| Context | Controller | Tests | Notes |
|---------|-----------|-------|-------|
| Session | DeviceController | 21 | Device registration + rename |
| Notification | PushSubscriptionController | 15 | Subscribe/unsubscribe/remove-all |
| Notification | NotificationController | 24 | List, markRead, markAllAsRead, delete |
| Notification | WebhookController | 21 | Admin-gated CRUD |
| UserPreference | AccentColorController | 7 | GET + PUT |
| UserPreference | AudioPreferencesController | 179 | Versioned save, history, rollback |
| UserPreference | LayoutPreferencesController | 33 | Strict 2-field payload |
| UserPreference | PlayerPreferencesController | 57 | Strict 9-field payload |
| UserPreference | EqDeviceProfileController | 33 | CRUD + activate, ownership and safe 404 responses |
| UserPreference | SidebarConfigController | 10 | Per-media-type config |
| UserPreference | ThemeMoodController | 7 | GET + PUT |
| Catalog | GenreController | 16 | CRUD, ROLE_ADMIN on write |
| Catalog | MemberSongLoveController, MemberAlbumLoveController, MemberArtistLoveController | 20 | Set, unset, state lookup and list per kind; visibility, library scope (`MemberMusicLoveTest`) |
| Shared | HealthCheckController | 5 | /health, /ready, /live probes |

## Bugs Found by Functional Tests

The functional suite has surfaced production bugs that were fixed:

- **Push subscribe `Assert\Choice`** — `Assert\Choice([...])` used positional args; Symfony 7 requires `Assert\Choice(choices: [...])`. Subscribe was always 500.
- **Notification `findByPublicId`** — passed a raw string to a `PublicIdType` Doctrine column, which rejects non-PublicId values. Mark-read and delete were always 500.
- **Notification `save()`** — never persisted the domain model's `publicId`, so the entity got a divergent listener-generated ID.
- **Notification `markAllAsRead`** — used `->set('e.isRead', true)`, which PHP coerced to string `"1"`, causing a PostgreSQL boolean type mismatch. Always 500.
- **Notification `markRead` controller** — returned the stale domain model (isRead:false) after marking read.
- **GenreController missing authorization** — `update()` and `destroy()` lacked `#[IsGranted('ROLE_ADMIN')]`. Any authenticated user could modify or delete genres.
- **Missing `user_theme_moods` migration** — the ThemeMood entity had no database table.

EQ profile show, update, delete, and activate now enforce ownership in the
application port implementation. Foreign, missing, and malformed profile IDs return
404, and unrelated administrators have no bypass. Default-profile deletion by its owner
still returns 422. The 33 functional tests exercise Symfony's firewall with the test
authenticator, not the production OAuth/DPoP handshake. Notification mark-read and
delete also have ownership guards and cross-user 403 regression coverage; the earlier
ownership warning in this guide was stale.

### Design Gaps Pinned by Tests

The design gap once pinned here is resolved, and functional regression tests cover it. `AudioPreferencesController`, `LayoutPreferencesController`, and `PlayerPreferencesController` now catch `PreferenceVersionConflict` and return `409 Conflict`.

