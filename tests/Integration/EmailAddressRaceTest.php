<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\Application\Command\User\CreateUserCommand;
use App\Auth\Application\Command\User\VerifyEmailCommand;
use App\Auth\Application\Port\EmailVerificationTokenRepositoryInterface;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Shared\Domain\Model\Email;
use App\Tests\Fixtures\Auth\SessionRequestRaces;
use App\Tests\Fixtures\QuickPassword;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Two writers of one email address at the same time, through the production firewall with real
 * PostgreSQL and Redis. The test makes the first change in a transaction it holds open, and a
 * request waits for it: a second account that takes the address is refused as for any address in
 * use, and an operator's word for an address its own link just verified changes nothing.
 */
final class EmailAddressRaceTest extends TestCase
{
    use SessionRequestRaces;

    /** @var list<string> the addresses of the accounts to delete */
    private array $addresses = [];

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
        foreach ($this->addresses as $address) {
            // The production kernel's writes commit outside any test transaction; durable events
            // have no user foreign key and leave with the account that produced them.
            $this->connection->executeStatement("DELETE FROM domain_event_outbox WHERE payload->>'user_id' IN (SELECT id::text FROM users WHERE email = ?)", [$address]);
            $this->connection->executeStatement('DELETE FROM oauth_access_tokens WHERE user_id IN (SELECT id FROM users WHERE email = ?)', [$address]);
            $this->connection->executeStatement('DELETE FROM users WHERE email = ?', [$address]);
        }
        $this->shutDownRaceKernel();
        parent::tearDown();
    }

    public function testAPendingAddressAnotherAccountTookMeanwhileIsNotConfirmed(): void
    {
        $contested = $this->address('contested');
        $user = $this->createUser('ROLE_USER');
        $user->requestEmailChange(new Email($contested));
        $this->users()->save($user);
        $this->issueVerificationToken($user, $contested, 'contested-address-token');
        [$session, , $keyPath] = $this->signInWithExportedKey($user);

        $answer = $this->raceAgainst(
            fn () => $this->createAccountWith($contested),
            fn (): array => $this->startSessionRequest($keyPath, $session['accessToken'], 'POST', '/api/auth/email/verify', ['token' => 'contested-address-token']),
        );

        self::assertSame(400, $answer['status'], json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertSame(
            ['email' => $user->getEmail(), 'pending_email' => null],
            $this->connection->fetchAssociative('SELECT email, pending_email FROM users WHERE id = ?', [$user->getId()->toString()]),
            'The account keeps its address and drops the pending one.',
        );
    }

    /** @return iterable<string, array{string}> */
    public static function operatorRequests(): iterable
    {
        yield 'a new account' => ['POST'];
        yield 'an email change' => ['PATCH'];
    }

    #[DataProvider('operatorRequests')]
    public function testAnOperatorsRequestForAnAddressTakenMeanwhileConflicts(string $method): void
    {
        $contested = $this->address('contested');
        $operator = $this->createUser('ROLE_SUPER_ADMIN');
        $target = $this->createUser('ROLE_USER');
        [$session, , $keyPath] = $this->signInWithExportedKey($operator);
        [$path, $payload] = $method === 'POST'
            ? ['/api/admin/users', ['email' => $contested, 'name' => 'Second', 'password' => self::PASSWORD]]
            : ['/api/admin/users/' . $target->getPublicId()->toString(), ['email' => $contested]];

        $answer = $this->raceAgainst(
            fn () => $this->createAccountWith($contested),
            fn (): array => $this->startSessionRequest($keyPath, $session['accessToken'], $method, $path, $payload),
        );

        self::assertSame(409, $answer['status'], json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertSame('First', $this->connection->fetchOne('SELECT name FROM users WHERE email = ?', [$contested]));
        self::assertSame($target->getEmail(), $this->connection->fetchOne('SELECT email FROM users WHERE id = ?', [$target->getId()->toString()]));
    }

    public function testAnAddressItsLinkVerifiedMeanwhileIsAnnouncedOnce(): void
    {
        $operator = $this->createUser('ROLE_SUPER_ADMIN');
        $user = User::register(new Email($this->address('unverified')), QuickPassword::hash(self::PASSWORD), 'Unverified');
        $this->users()->save($user);
        $this->issueVerificationToken($user, (string) $user->getEmail(), 'own-address-token');
        [$session, , $keyPath] = $this->signInWithExportedKey($operator);

        $answer = $this->raceAgainst(
            fn () => $this->bus()->dispatch(new VerifyEmailCommand('own-address-token', $user->getId()->toString(), null)),
            fn (): array => $this->startSessionRequest($keyPath, $session['accessToken'], 'POST', '/api/admin/users/' . $user->getPublicId()->toString() . '/verify-email', []),
        );

        self::assertSame(200, $answer['status'], json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertSame(1, $this->connection->fetchOne(
            "SELECT count(*) FROM domain_event_outbox WHERE event_name = 'user.email_verified' AND payload->>'user_id' = ?",
            [$user->getId()->toString()],
        ));
    }

    private function address(string $label): string
    {
        return $this->addresses[] = 'address-claim-' . $label . '-' . (random_bytes(8) |> bin2hex(...)) . '@baander.app';
    }

    private function createAccountWith(string $address): void
    {
        $this->bus()->dispatch(new CreateUserCommand(new Email($address), 'First', self::PASSWORD, ['ROLE_USER']));
    }

    private function createUser(string $role): User
    {
        $user = User::createByOperator(new Email($this->address('holder')), QuickPassword::hash(self::PASSWORD), 'Holder', [$role]);
        $this->users()->save($user);

        return $user;
    }

    private function users(): UserRepositoryInterface
    {
        $users = $this->kernel->getContainer()->get('oauth.acceptance.users');
        self::assertInstanceOf(UserRepositoryInterface::class, $users);

        return $users;
    }

    private function issueVerificationToken(User $user, string $address, string $token): void
    {
        $tokens = $this->kernel->getContainer()->get('oauth.acceptance.email_verification_tokens');
        self::assertInstanceOf(EmailVerificationTokenRepositoryInterface::class, $tokens);
        $tokens->issue($user->getId(), new Email($address), $token, new \DateTimeImmutable('+1 hour'));
    }
}
