<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\Application\Command\User\CreateGuestAccountCommand;
use App\Auth\Application\DTO\GuestSetupLink;
use App\Auth\Domain\Model\GuestAccountExpiry;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Shared\Domain\Model\Email;
use App\Tests\Fixtures\Auth\SessionRequestRaces;
use App\Tests\Fixtures\QuickPassword;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * A guest's sign-in, refresh or setup that passed its access gate before the guest's expiry, and
 * reaches issuance while a change that moves the expiry into the past holds the guest's row,
 * through the production kernel with real PostgreSQL and Redis. Issuance and refresh check the
 * account's access again under that row's lock: the grant gets no token pair, and nothing it
 * would have spent is spent.
 */
final class GuestExpiryIssuanceRaceTest extends TestCase
{
    use SessionRequestRaces;

    /** @var list<string> ids of the accounts a test created */
    private array $created = [];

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
        foreach ($this->created as $userId) {
            // The production kernel's writes commit outside any test transaction; durable events
            // have no user foreign key and leave with the account that produced them.
            $this->connection->executeStatement("DELETE FROM domain_event_outbox WHERE payload->>'user_id' = ?", [$userId]);
            $this->connection->executeStatement('DELETE FROM oauth_access_tokens WHERE user_id = ?', [$userId]);
            $this->connection->executeStatement('DELETE FROM users WHERE id = ?', [$userId]);
        }
        $this->shutDownRaceKernel();
        parent::tearDown();
    }

    public function testAPasswordSignInWhoseGuestExpiresWhileItWaitsGetsNoTokens(): void
    {
        $guest = $this->guestWithPassword();

        $answer = $this->raceAgainst(
            fn () => $this->expire($guest),
            fn (): array => $this->startChild('totp-login-race.php', [(string) $guest->getEmail(), self::PASSWORD, '']),
        );

        self::assertSame(401, $answer['status'], json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertSame('AUTH_INVALID_CREDENTIALS', $answer['body']['error']['code'] ?? null);
        self::assertSame('This account has been disabled.', $answer['body']['error']['message'] ?? null, 'The sign-in answers as for a disabled account.');
        self::assertSame(0, $this->storedAccessTokens($guest), 'The sign-in stored no token.');
    }

    public function testARefreshWhoseGuestExpiresWhileItWaitsIsRefusedAndKeepsItsToken(): void
    {
        $guest = $this->guestWithPassword();
        [$session, , $keyPath] = $this->signInWithExportedKey($guest);

        $answer = $this->raceAgainst(
            fn () => $this->expire($guest),
            fn (): array => $this->startChild('refresh-race.php', [$keyPath, 'refresh', $session['refreshToken']]),
        );

        self::assertSame(401, $answer['status'], json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertSame(1, $this->storedAccessTokens($guest), 'The refresh stored no new token.');
        self::assertSame(1, (int) $this->connection->fetchOne(
            'SELECT count(*) FROM oauth_refresh_tokens WHERE token_id = ? AND used_at IS NULL AND NOT revoked',
            [hash('sha256', $session['refreshToken'])],
        ), 'The refresh token is neither consumed nor revoked.');
    }

    public function testAGuestSetupWhoseGuestExpiresWhileItWaitsIsRefusedAndKeepsItsLink(): void
    {
        $link = $this->bus()->dispatch(new CreateGuestAccountCommand('Racing guest', GuestAccountExpiry::Week))
            ->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(GuestSetupLink::class, $link);
        $guest = $link->user;
        $this->created[] = $guest->getId()->toString();

        $answer = $this->raceAgainst(
            fn () => $this->expire($guest),
            fn (): array => $this->startChild('guest-setup-race.php', [
                '/api/auth/guest-setup/password',
                json_encode(['token' => self::setupToken($link), 'email' => $this->address(), 'password' => self::PASSWORD], JSON_THROW_ON_ERROR),
            ]),
        );

        self::assertSame(410, $answer['status'], json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertSame('invalid', $answer['body']['error']['details']['reason'] ?? null);
        self::assertSame(0, $this->storedAccessTokens($guest), 'The setup started no session.');
        self::assertNull($this->connection->fetchOne('SELECT used_at FROM guest_setup_tokens WHERE user_id = ?', [$guest->getId()->toString()]), 'The link is not spent.');
        self::assertNull($this->connection->fetchOne('SELECT password FROM users WHERE id = ?', [$guest->getId()->toString()]), 'The setup stored no credential.');
    }

    /** Moves the guest's expiry into the past, as of the database clock, inside the test's transaction. */
    private function expire(User $guest): void
    {
        $this->connection->executeStatement(
            "UPDATE users SET guest_expires_at = clock_timestamp() - interval '1 second' WHERE id = ?",
            [$guest->getId()->toString()],
        );
    }

    /** A guest with an address and a password, whose expiry is a day away. */
    private function guestWithPassword(): User
    {
        $guest = User::createGuest('Racing guest', new \DateTimeImmutable('+1 day'));
        $guest->assignVerifiedEmail(new Email($this->address()));
        $guest->changePassword(QuickPassword::hash(self::PASSWORD));
        $users = $this->kernel->getContainer()->get('oauth.acceptance.users');
        self::assertInstanceOf(UserRepositoryInterface::class, $users);
        $users->save($guest);
        $this->created[] = $guest->getId()->toString();

        return $guest;
    }

    private function address(): string
    {
        return 'expiring-guest-' . (random_bytes(8) |> bin2hex(...)) . '@baander.app';
    }

    /** The link carries its token in the URL fragment. */
    private static function setupToken(GuestSetupLink $link): string
    {
        $fragment = parse_url($link->url, PHP_URL_FRAGMENT);
        self::assertIsString($fragment);
        parse_str($fragment, $parameters);
        self::assertIsString($parameters['token'] ?? null);

        return $parameters['token'];
    }

    private function storedAccessTokens(User $user): int
    {
        return (int) $this->connection->fetchOne('SELECT count(*) FROM oauth_access_tokens WHERE user_id = ?', [$user->getId()->toString()]);
    }

    /**
     * Starts one of the Auth race children over the shared key directory, with this test's client IP.
     *
     * @param list<string> $arguments the script's arguments after the client IP
     *
     * @return array{process: resource, output: resource, application: string}
     */
    private function startChild(string $script, array $arguments): array
    {
        $application = 'guest_expiry_race_' . (random_bytes(6) |> bin2hex(...));
        $output = tmpfile();
        self::assertIsResource($output);
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/Fixtures/Auth/' . $script, self::$raceDirectory, $application, $this->ip, ...$arguments],
            [0 => ['file', '/dev/null', 'r'], 1 => $output, 2 => $output],
            $pipes,
        );
        self::assertIsResource($process);

        return ['process' => $process, 'output' => $output, 'application' => $application];
    }
}
