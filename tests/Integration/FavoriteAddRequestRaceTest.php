<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Shared\Domain\Model\Email;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Auth\SessionRequestRaces;
use App\Tests\Fixtures\Catalog\AlbumMergeRace;
use PHPUnit\Framework\TestCase;

/**
 * Two requests of one user add the same favorite at once, through the production firewall and
 * kernel with real PostgreSQL and Redis. The request that comes second answers 201 with the
 * favorite the first committed, as a repeated add does, instead of failing on the key that allows
 * a user one favorite of an item.
 */
final class FavoriteAddRequestRaceTest extends TestCase
{
    use SessionRequestRaces;

    private ?User $user = null;
    private ?string $library = null;

    public static function tearDownAfterClass(): void
    {
        self::removeRaceDirectory();
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        $this->bootRaceKernel();
    }

    protected function tearDown(): void
    {
        while ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }
        // The production kernel's writes commit outside any test transaction. The library takes
        // its album and the user's access with it, the user its favorites; durable events have no
        // user foreign key and leave with the account that produced them.
        if ($this->library !== null) {
            $this->connection->executeStatement('DELETE FROM libraries WHERE id = ?', [$this->library]);
        }
        if ($this->user !== null) {
            $userId = $this->user->getId()->toString();
            $this->connection->executeStatement("DELETE FROM domain_event_outbox WHERE payload->>'user_id' = ?", [$userId]);
            $this->connection->executeStatement('DELETE FROM oauth_access_tokens WHERE user_id = ?', [$userId]);
            $this->connection->executeStatement('DELETE FROM users WHERE id = ?', [$userId]);
        }
        $this->shutDownRaceKernel();
        parent::tearDown();
    }

    /**
     * The other request has stored the favorite and not committed when this one adds it. This
     * request's insert waits for it on the key and, once it commits, the request answers 201 with
     * its favorite.
     */
    public function testAnAddThatWaitedOnAnUncommittedAddOfTheSameFavoriteAnswers201WithTheCommittedOne(): void
    {
        $user = $this->createUser();
        $album = $this->albumVisibleTo($user);
        [$session, , $keyPath] = $this->signInWithExportedKey($user);
        $committed = (new PublicId())->toString();

        $this->connection->beginTransaction();
        $this->connection->executeStatement(
            "INSERT INTO user_favorites (id, public_id, user_id, entity_type, entity_public_id, created_at, updated_at) VALUES (?, ?, ?, 'album', ?, now(), now())",
            [(new Uuid())->toString(), $committed, $user->getId()->toString(), $album],
        );
        $add = $this->startSessionRequest($keyPath, $session['accessToken'], 'POST', '/api/favorites/', [
            'entityType' => 'album',
            'entityPublicId' => $album,
        ]);
        $this->awaitWaitOnThisSession($add);
        self::assertStringStartsWith(
            'INSERT INTO user_favorites',
            (string) $this->observer()->fetchOne('SELECT query FROM pg_stat_activity WHERE application_name = ?', [$add['application']]),
            'The request waits in its insert of the favorite, not before it.',
        );
        $this->connection->commit();

        $answer = $this->finish($add);
        self::assertSame(201, $answer['status'], json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertSame($committed, $answer['body']['publicId'] ?? null);
        self::assertSame(
            [$committed],
            $this->connection->fetchFirstColumn('SELECT public_id FROM user_favorites WHERE user_id = ?', [$user->getId()->toString()]),
        );
    }

    private function createUser(): User
    {
        $address = 'favorite-race-' . (random_bytes(8) |> bin2hex(...)) . '@baander.app';
        $user = User::createByOperator(new Email($address), password_hash(self::PASSWORD, PASSWORD_BCRYPT), 'Racing listener', ['ROLE_USER']);
        $users = $this->kernel->getContainer()->get('oauth.acceptance.users');
        self::assertInstanceOf(UserRepositoryInterface::class, $users);
        $users->save($user);
        $this->user = $user;

        return $user;
    }

    private function albumVisibleTo(User $user): string
    {
        $tag = random_bytes(6) |> bin2hex(...);
        $this->library = (new Uuid())->toString();
        $this->connection->executeStatement(
            "INSERT INTO libraries (id, public_id, name, slug, path, type, created_at, updated_at) VALUES (?, ?, ?, ?, ?, 'music', now(), now())",
            [$this->library, (new PublicId())->toString(), 'Favorites ' . $tag, 'favorites-' . $tag, '/music/favorites-' . $tag],
        );
        $this->connection->executeStatement(
            'INSERT INTO user_library_access (user_id, library_id) VALUES (?, ?)',
            [$user->getId()->toString(), $this->library],
        );
        $album = AlbumMergeRace::insertAlbum($this->connection, $this->library, 'Abbey Road');

        return (string) $this->connection->fetchOne('SELECT public_id FROM albums WHERE id = ?', [$album]);
    }
}
