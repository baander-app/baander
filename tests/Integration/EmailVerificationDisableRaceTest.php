<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\Application\Command\User\DisableUserCommand;
use App\Auth\Application\Command\User\EnableUserCommand;
use App\Auth\Application\Port\EmailVerificationTokenRepositoryInterface;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Shared\Domain\Model\Email;
use App\Tests\Fixtures\Auth\SessionRequestRaces;
use App\Tests\Fixtures\Auth\SignedDpopProof;
use App\Tests\Fixtures\QuickPassword;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * An email verification link redeemed while an operator's disable of the account holds the
 * account's row, through the production firewall with real PostgreSQL and Redis. The disable
 * stands: the verification of the current address is refused once the disable commits, and the
 * confirmation of a pending address is refused for the session the disable ended, keeping its
 * link for later.
 */
final class EmailVerificationDisableRaceTest extends TestCase
{
    use SessionRequestRaces;

    /** @var list<User> */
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
        foreach ($this->created as $user) {
            $userId = $user->getId()->toString();
            // The production kernel's writes commit outside any test transaction; durable events
            // have no user foreign key and leave with the account that produced them.
            $this->connection->executeStatement("DELETE FROM domain_event_outbox WHERE payload->>'user_id' = ?", [$userId]);
            $this->connection->executeStatement('DELETE FROM oauth_access_tokens WHERE user_id = ?', [$userId]);
            $this->connection->executeStatement('DELETE FROM users WHERE id = ?', [$userId]);
        }
        $this->shutDownRaceKernel();
        parent::tearDown();
    }

    /**
     * The link reaches the account's row while the disable holds it, and is refused once the
     * disable commits: the address stays unverified and no EmailVerified event is recorded.
     */
    public function testAVerificationOfTheCurrentAddressThatWaitedOnADisableIsRefused(): void
    {
        $user = $this->createUser(verified: false);
        $this->issueVerificationToken($user, $user->getEmail(), 'current-address-race-token');
        [$session, , $keyPath] = $this->signInWithExportedKey($user);

        $answer = $this->raceAgainst(
            fn () => $this->bus()->dispatch(new DisableUserCommand($user->getEmail())),
            fn (): array => $this->startSessionRequest($keyPath, $session['accessToken'], 'POST', '/api/auth/email/verify', ['token' => 'current-address-race-token']),
        );

        self::assertSame(400, $answer['status'], json_encode($answer, JSON_THROW_ON_ERROR));
        $stored = $this->storedUser($user);
        self::assertTrue($stored['disabled'], 'The account stays disabled.');
        self::assertNull($stored['email_verified_at'], 'The address stays unverified.');
        self::assertSame(0, $this->emailVerifiedEvents($user));
    }

    /**
     * The confirmation of a pending address waits on the disable, which ends the session that
     * opened the link: it is refused with credentials_changed and confirms nothing, and the link
     * confirms the address once the account is enabled and signed in again.
     */
    public function testAPendingAddressConfirmationThatWaitedOnADisableKeepsItsLink(): void
    {
        $user = $this->createUser(verified: true);
        $pending = $this->address('pending');
        $this->requestEmailChange($user, $pending, 'pending-address-race-token');
        [$session, , $keyPath] = $this->signInWithExportedKey($user);

        $answer = $this->raceAgainst(
            fn () => $this->bus()->dispatch(new DisableUserCommand($user->getEmail())),
            fn (): array => $this->startSessionRequest($keyPath, $session['accessToken'], 'POST', '/api/auth/email/verify', ['token' => 'pending-address-race-token']),
        );

        self::assertSame(401, $answer['status'], json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertSame('credentials_changed', $answer['body']['error']['details']['reason'] ?? null);
        $stored = $this->storedUser($user);
        self::assertSame([$user->getEmail(), $pending], [$stored['email'], $stored['pending_email']], 'The pending address is not confirmed.');
        self::assertSame(0, $this->emailVerifiedEvents($user));

        $this->bus()->dispatch(new EnableUserCommand($user->getEmail()));
        $key = new SignedDpopProof();
        $again = $this->signIn($user, $key);
        $confirmed = $this->send('POST', '/api/auth/email/verify', $again['accessToken'], $key, ['token' => 'pending-address-race-token']);
        self::assertTrue($this->emailChanged($confirmed), 'The kept link confirms the address.');
        self::assertSame($pending, $this->storedUser($user)['email']);
    }

    /** Without a competing disable, a link verifies the current address and another confirms a pending one. */
    public function testWithoutADisableTheCurrentAddressIsVerifiedAndAPendingOneConfirmed(): void
    {
        $user = $this->createUser(verified: false);
        $this->issueVerificationToken($user, $user->getEmail(), 'current-address-token');
        $key = new SignedDpopProof();
        $session = $this->signIn($user, $key);

        $verified = $this->send('POST', '/api/auth/email/verify', $session['accessToken'], $key, ['token' => 'current-address-token']);

        self::assertFalse($this->emailChanged($verified));
        self::assertNotNull($this->storedUser($user)['email_verified_at']);
        self::assertSame(1, $this->emailVerifiedEvents($user));

        $pending = $this->address('pending');
        $this->requestEmailChange($user, $pending, 'pending-address-token');
        $confirmed = $this->send('POST', '/api/auth/email/verify', $session['accessToken'], $key, ['token' => 'pending-address-token']);

        self::assertTrue($this->emailChanged($confirmed));
        $stored = $this->storedUser($user);
        self::assertSame([$pending, null], [$stored['email'], $stored['pending_email']]);
        self::assertSame(2, $this->emailVerifiedEvents($user));
    }

    private function address(string $label): string
    {
        return 'verification-race-' . $label . '-' . (random_bytes(8) |> bin2hex(...)) . '@baander.app';
    }

    private function users(): UserRepositoryInterface
    {
        $users = $this->kernel->getContainer()->get('oauth.acceptance.users');
        self::assertInstanceOf(UserRepositoryInterface::class, $users);

        return $users;
    }

    /** An account an operator created, whose address counts as verified, or a registered one whose address does not. */
    private function createUser(bool $verified): User
    {
        $address = new Email($this->address($verified ? 'previous' : 'current'));
        $hash = QuickPassword::hash(self::PASSWORD);
        $user = $verified
            ? User::createByOperator($address, $hash, 'Racing changer', ['ROLE_USER'])
            : User::register($address, $hash, 'Racing verifier');
        $this->users()->save($user);
        $this->created[] = $user;

        return $user;
    }

    private function issueVerificationToken(User $user, ?string $address, string $token): void
    {
        self::assertIsString($address);
        $tokens = $this->kernel->getContainer()->get('oauth.acceptance.email_verification_tokens');
        self::assertInstanceOf(EmailVerificationTokenRepositoryInterface::class, $tokens);
        $tokens->issue($user->getId(), new Email($address), $token, new \DateTimeImmutable('+1 hour'));
    }

    /** Holds the address as the user's pending change, with the token its link would carry. */
    private function requestEmailChange(User $user, string $address, string $token): void
    {
        $stored = $this->users()->findByUuid($user->getId());
        self::assertInstanceOf(User::class, $stored);
        $stored->requestEmailChange(new Email($address));
        // Saving a new pending address revokes the user's verification tokens, so the token follows.
        $this->users()->save($stored);
        $this->issueVerificationToken($user, $address, $token);
    }

    /** @return array{email: string, pending_email: string|null, email_verified_at: string|null, disabled: bool} */
    private function storedUser(User $user): array
    {
        $stored = $this->connection->fetchAssociative(
            'SELECT email, pending_email, email_verified_at, disabled FROM users WHERE id = ?',
            [$user->getId()->toString()],
        );
        self::assertIsArray($stored);

        /** @var array{email: string, pending_email: string|null, email_verified_at: string|null, disabled: bool} $stored */
        return $stored;
    }

    /** The emailChanged flag of a verification that succeeded. */
    private function emailChanged(Response $response): bool
    {
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $decoded = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsBool($decoded['data']['emailChanged'] ?? null);

        return $decoded['data']['emailChanged'];
    }

    private function emailVerifiedEvents(User $user): int
    {
        return (int) $this->connection->fetchOne(
            "SELECT count(*) FROM domain_event_outbox WHERE event_name = 'user.email_verified' AND payload->>'user_id' = ?",
            [$user->getId()->toString()],
        );
    }
}
