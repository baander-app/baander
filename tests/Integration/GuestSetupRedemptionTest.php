<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\Application\Command\User\CompleteGuestPasswordSetupCommand;
use App\Auth\Application\Command\User\CreateGuestAccountCommand;
use App\Auth\Application\Command\User\DisableExpiredGuestAccountsCommand;
use App\Auth\Application\Command\User\DisableUserCommand;
use App\Auth\Application\Command\User\ExtendGuestAccountCommand;
use App\Auth\Application\Command\User\IssueGuestSetupLinkCommand;
use App\Auth\Application\DTO\GuestSetupLink;
use App\Auth\Application\Port\EmailVerificationTokenRepositoryInterface;
use App\Auth\Domain\Model\GuestAccountExpiry;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Shared\Domain\Model\Email;
use App\Tests\Fixtures\Auth\AccessTokenTestKey;
use App\Tests\Fixtures\Auth\FirstPartyOAuthClient;
use App\Tests\Fixtures\Auth\PasswordChangeOAuthKernel;
use App\Tests\Fixtures\Auth\SignedDpopProof;
use App\Tests\Fixtures\Auth\WebAuthnTestCredential;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * A guest's setup link through the production firewall with real PostgreSQL and Redis: one
 * token sets up one credential and starts one session, a new link ends what the old one set up,
 * and the session a setup starts reaches the member routes of a verified account.
 */
final class GuestSetupRedemptionTest extends TestCase
{
    private const string ORIGIN = 'https://baander.app';
    private const string PASSWORD = 'guest-setup-password';
    private const int CHILD_STARTUP_SECONDS = 60;
    private const int LOCK_WAIT_SECONDS = 20;

    private static string $sharedDirectory;
    private PasswordChangeOAuthKernel $kernel;
    private EntityManagerInterface $manager;
    private Connection $connection;
    private UserRepositoryInterface $users;
    /** @var list<string> ids of the accounts a test created */
    private array $created = [];
    private string $ip;
    private Connection $observer;

    public static function tearDownAfterClass(): void
    {
        if (isset(self::$sharedDirectory)) {
            new Filesystem()->remove(self::$sharedDirectory);
        }
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        $url = getenv('OUTBOX_TEST_DATABASE_URL');
        if ($url === false || $url === '') {
            self::markTestSkipped('Disposable PostgreSQL and Redis services are required.');
        }
        if (!isset(self::$sharedDirectory)) {
            self::$sharedDirectory = sys_get_temp_dir() . '/baander-guest-setup-' . bin2hex(random_bytes(8));
            self::assertTrue(mkdir(self::$sharedDirectory, 0700));
            AccessTokenTestKey::create(self::$sharedDirectory);
        }
        $this->kernel = new PasswordChangeOAuthKernel(self::$sharedDirectory, $url);
        $this->kernel->boot();
        $container = $this->kernel->getContainer();
        $manager = $container->get('oauth.acceptance.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $manager);
        $this->manager = $manager;
        $this->connection = $manager->getConnection();
        $users = $container->get('oauth.acceptance.users');
        self::assertInstanceOf(UserRepositoryInterface::class, $users);
        $this->users = $users;
        // Login limits are per client IP; isolate each test's budget.
        $this->ip = sprintf('10.%d.%d.%d', random_int(0, 255), random_int(0, 255), random_int(1, 254));

        // The first-party client `app:auth:setup-clients` seeds; it is left in place.
        FirstPartyOAuthClient::entity($container, $manager);
    }

    protected function tearDown(): void
    {
        foreach ($this->created as $userId) {
            // These production-kernel writes commit independently of DAMA. Durable events
            // have no user foreign key and must leave with the account that produced them.
            $this->connection->executeStatement(
                "DELETE FROM domain_event_outbox WHERE payload->>'user_id' = :userId",
                ['userId' => $userId],
            );
            // Refresh tokens and token metadata cascade from access tokens.
            $this->connection->executeStatement('DELETE FROM oauth_access_tokens WHERE user_id = ?', [$userId]);
            $this->connection->executeStatement('DELETE FROM users WHERE id = ?', [$userId]);
        }
        if (isset($this->observer)) {
            $this->observer->close();
        }
        $this->kernel->shutdown();
        parent::tearDown();
    }

    /**
     * A password setup holds the guest's row while a passkey setup with the same token reaches
     * issuance. Once the password setup commits, the passkey setup is told the link was used,
     * and stores nothing: the guest has one session and one credential.
     */
    public function testTwoConcurrentRedemptionsOfOneTokenStartOneSessionAndStoreOneCredential(): void
    {
        $this->assertReadCommitted();
        [$guest, $token] = $this->createGuest();
        $registration = $this->passkeyRegistration($guest, $token);

        $this->connection->beginTransaction();
        try {
            $this->bus()->dispatch(new CompleteGuestPasswordSetupCommand(
                token: $token,
                email: $this->address(),
                password: self::PASSWORD,
                dpopJkt: new SignedDpopProof()->thumbprint(),
            ));
            $late = $this->startSetup('/api/auth/guest-setup/passkey', $registration);
            $this->awaitWaitOnThisSession($late);
            $this->connection->commit();
        } catch (\Throwable $failure) {
            $this->connection->rollBack();
            throw $failure;
        }

        $answer = $this->finish($late);

        self::assertSame(410, $answer['status'], json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertSame('used', $answer['body']['error']['details']['reason'] ?? null);
        self::assertSame(0, $this->storedPasskeys($guest), 'The losing redemption stored no passkey.');
        self::assertSame(1, $this->liveAccessTokens($guest), 'Only the winning redemption started a session.');
        self::assertNotNull($this->storedPasswordHash($guest), 'The winning redemption set the password.');
    }

    /**
     * A new link is issued while a passkey setup with the old token reaches issuance. Once the
     * new link commits, the old one is refused: it set up no credential and started no session,
     * and the new link still sets the guest up.
     */
    public function testARedemptionRacingANewLinkGetsNothingAndTheNewLinkWorks(): void
    {
        $this->assertReadCommitted();
        [$guest, $token] = $this->createGuest();
        $registration = $this->passkeyRegistration($guest, $token);

        $this->connection->beginTransaction();
        try {
            $link = $this->bus()->dispatch(new IssueGuestSetupLinkCommand($guest->getPublicId()->toString()))
                ->last(HandledStamp::class)?->getResult();
            self::assertInstanceOf(GuestSetupLink::class, $link);
            $late = $this->startSetup('/api/auth/guest-setup/passkey', $registration);
            $this->awaitWaitOnThisSession($late);
            $this->connection->commit();
        } catch (\Throwable $failure) {
            $this->connection->rollBack();
            throw $failure;
        }

        $answer = $this->finish($late);

        self::assertSame(410, $answer['status'], json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertSame('invalid', $answer['body']['error']['details']['reason'] ?? null);
        self::assertSame(0, $this->storedPasskeys($guest));
        self::assertSame(0, $this->liveAccessTokens($guest));
        self::assertNull($this->storedPasswordHash($guest));

        [$session, $key] = $this->setUpWithPassword(self::token($link), $this->address());
        self::assertSame(200, $this->me($session['accessToken'], $key)->getStatusCode());
    }

    public function testANewLinkRemovesTheGuestsPasskeyAndEndsTheirSessionsAtOnce(): void
    {
        [$guest, $token] = $this->createGuest();
        [$session, $key] = $this->setUpWithPasskey($guest, $token);
        self::assertSame(1, $this->storedPasskeys($guest));
        self::assertSame(200, $this->me($session['accessToken'], $key)->getStatusCode());

        $this->bus()->dispatch(new IssueGuestSetupLinkCommand($guest->getPublicId()->toString()));

        self::assertSame(0, $this->storedPasskeys($guest), 'The new link removes the passkey the old one set up.');
        self::assertSame(401, $this->me($session['accessToken'], $key)->getStatusCode(), 'The access token is refused at once.');
        self::assertSame(401, $this->refresh($session['refreshToken'], $key)->getStatusCode(), 'The refresh token cannot refresh.');
        self::assertSame(0, $this->liveAccessTokens($guest));
    }

    public function testNewlySetUpGuestsReachAPartyRouteAndTheWebSocketTicketRoute(): void
    {
        [$passkeyGuest, $passkeyToken] = $this->createGuest();
        [$passwordGuest, $passwordToken] = $this->createGuest();
        $sessions = [
            'passkey' => $this->setUpWithPasskey($passkeyGuest, $passkeyToken),
            'password' => $this->setUpWithPassword($passwordToken, $this->address()),
        ];

        foreach ($sessions as $kind => [$session, $key]) {
            $party = $this->send('GET', '/api/party/sessions/', $session['accessToken'], $key);
            self::assertSame(200, $party->getStatusCode(), $kind . ': ' . $party->getContent());
            $ticket = $this->send('POST', '/api/ws/tickets', $session['accessToken'], $key, headers: ['Origin' => self::applicationOrigin()]);
            self::assertSame(200, $ticket->getStatusCode(), $kind . ': ' . $ticket->getContent());
        }
    }

    public function testPasswordSignInWithTheSetUpAddressWorksOnlyAfterItsVerificationLinkIsUsed(): void
    {
        [$guest, $token] = $this->createGuest();
        $address = $this->address();
        [$session, $key] = $this->setUpWithPassword($token, $address);

        self::assertSame(401, $this->signIn($address, self::PASSWORD)->getStatusCode(), 'An unverified address signs nobody in.');

        $this->verifyAddress($guest, $session, $key, $address);

        $signedIn = $this->signIn($address, self::PASSWORD);
        self::assertSame(200, $signedIn->getStatusCode(), (string) $signedIn->getContent());
    }

    public function testAnExpiredGuestIsRefusedLikeADisabledAccountBeforeTheSweepDisablesIt(): void
    {
        $member = User::createByOperator(new Email($this->address()), password_hash(self::PASSWORD, PASSWORD_BCRYPT), 'Disabled member', ['ROLE_USER']);
        $this->users->save($member);
        $this->created[] = $member->getId()->toString();
        $this->bus()->dispatch(new DisableUserCommand($member->getPublicId()->toString()));
        $disabled = $this->signIn((string) $member->getEmail(), self::PASSWORD);

        [$guest, $token] = $this->createGuest();
        $address = $this->address();
        [$session, $key] = $this->setUpWithPassword($token, $address);
        $this->verifyAddress($guest, $session, $key, $address);
        $this->expire($guest);

        $expired = $this->signIn($address, self::PASSWORD);

        self::assertSame($disabled->getStatusCode(), $expired->getStatusCode(), (string) $expired->getContent());
        self::assertSame(
            json_decode((string) $disabled->getContent(), true, flags: JSON_THROW_ON_ERROR),
            json_decode((string) $expired->getContent(), true, flags: JSON_THROW_ON_ERROR),
        );
        self::assertSame(401, $this->me($session['accessToken'], $key)->getStatusCode(), 'The expiry ends API access at once.');
        self::assertSame(401, $this->refresh($session['refreshToken'], $key)->getStatusCode(), 'The expiry ends refreshing at once.');
        self::assertFalse($this->isDisabled($guest), 'Only the expiry refused the guest; the sweep has not run.');

        $this->bus()->dispatch(new DisableExpiredGuestAccountsCommand());

        self::assertTrue($this->isDisabled($guest));
        self::assertSame(0, $this->liveAccessTokens($guest), 'The sweep revokes the expired guest\'s sessions.');
        self::assertSame(
            json_decode((string) $disabled->getContent(), true, flags: JSON_THROW_ON_ERROR),
            json_decode((string) $this->signIn($address, self::PASSWORD)->getContent(), true, flags: JSON_THROW_ON_ERROR),
        );
    }

    public function testAGuestExtendedBeforeTheSweepKeepsTheirSessionAndSignsInAgain(): void
    {
        [$guest, $token] = $this->createGuest();
        $address = $this->address();
        [$session, $key] = $this->setUpWithPassword($token, $address);
        $this->verifyAddress($guest, $session, $key, $address);
        $this->expire($guest);
        self::assertSame(401, $this->me($session['accessToken'], $key)->getStatusCode());

        $this->bus()->dispatch(new ExtendGuestAccountCommand($guest->getPublicId()->toString(), GuestAccountExpiry::Week));

        self::assertSame(200, $this->me($session['accessToken'], $key)->getStatusCode(), 'The extension restores the session the expiry refused.');
        $signedIn = $this->signIn($address, self::PASSWORD);
        self::assertSame(200, $signedIn->getStatusCode(), (string) $signedIn->getContent());
    }

    /**
     * A guest who set up a passkey and signed out signs in again through the passkey login,
     * with options that name no account, as the web login page does. From its expiry it gets
     * the disabled account's answer, before the sweep disables it.
     */
    public function testAGuestWhoSetUpAPasskeySignsInAgainWithItUntilTheExpiry(): void
    {
        [$guest, $token] = $this->createGuest();
        $credential = new WebAuthnTestCredential($guest->getPublicId()->toString(), PasswordChangeOAuthKernel::RELYING_PARTY);
        [$setUp, $setUpKey] = $this->setUpWithPasskey($guest, $token, $credential);
        $signedOut = $this->send('POST', '/api/auth/logout', $setUp['accessToken'], $setUpKey);
        self::assertSame(200, $signedOut->getStatusCode(), (string) $signedOut->getContent());
        self::assertSame(0, $this->liveAccessTokens($guest));

        $key = new SignedDpopProof();
        $signedIn = $this->passkeySignIn($credential, $key);

        self::assertSame(200, $signedIn->getStatusCode(), (string) $signedIn->getContent());
        $data = json_decode((string) $signedIn->getContent(), true, flags: JSON_THROW_ON_ERROR)['data'];
        self::assertSame([$guest->getPublicId()->toString(), true], [$data['user']['publicId'], $data['user']['guest']]);
        self::assertIsString($data['refreshToken']);
        self::assertSame(200, $this->me($data['accessToken'], $key)->getStatusCode());

        $this->expire($guest);
        $expired = $this->passkeySignIn($credential, new SignedDpopProof());

        self::assertSame(401, $expired->getStatusCode(), (string) $expired->getContent());
        self::assertFalse($this->isDisabled($guest), 'Only the expiry refused the guest; the sweep has not run.');

        $this->bus()->dispatch(new DisableExpiredGuestAccountsCommand());
        $disabled = $this->passkeySignIn($credential, new SignedDpopProof());

        self::assertTrue($this->isDisabled($guest));
        self::assertSame($disabled->getStatusCode(), $expired->getStatusCode());
        self::assertSame(
            json_decode((string) $disabled->getContent(), true, flags: JSON_THROW_ON_ERROR),
            json_decode((string) $expired->getContent(), true, flags: JSON_THROW_ON_ERROR),
        );
    }

    /**
     * Moves the guest's expiry into the past without running the sweep that disables expired guests.
     *
     * The UPDATE bypasses the entity manager, whose identity map still holds the guest as an
     * earlier request loaded it. The web server clears the pooled manager when each request's
     * coroutine ends; this kernel serves every request in one context, so the helper clears it.
     */
    private function expire(User $guest): void
    {
        $this->connection->executeStatement(
            "UPDATE users SET guest_expires_at = now() - interval '1 minute' WHERE id = ?",
            [$guest->getId()->toString()],
        );
        $this->manager->clear();
    }

    private function isDisabled(User $user): bool
    {
        return (bool) $this->connection->fetchOne('SELECT disabled FROM users WHERE id = ?', [$user->getId()->toString()]);
    }

    private function assertReadCommitted(): void
    {
        // The fence re-reads the account's epoch in a statement of its own after the lock.
        self::assertSame('read committed', $this->connection->fetchOne('SHOW default_transaction_isolation'));
    }

    private function bus(): MessageBusInterface
    {
        $bus = $this->kernel->getContainer()->get('oauth.acceptance.bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);

        return $bus;
    }

    /** @return array{User, string} the guest and the token of their setup link */
    private function createGuest(): array
    {
        $link = $this->bus()->dispatch(new CreateGuestAccountCommand('Party guest', GuestAccountExpiry::Week))
            ->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(GuestSetupLink::class, $link);
        $this->created[] = $link->user->getId()->toString();

        return [$link->user, self::token($link)];
    }

    /** The ticket route admits the application's own origin, which the kernel derives from APP_URL. */
    private static function applicationOrigin(): string
    {
        $url = $_SERVER['APP_URL'] ?? $_ENV['APP_URL'] ?? null;
        self::assertIsString($url);
        $parts = parse_url($url);
        self::assertIsArray($parts);
        self::assertIsString($parts['scheme'] ?? null);
        self::assertIsString($parts['host'] ?? null);

        return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    /** The link carries its token in the URL fragment, which the browser never sends. */
    private static function token(GuestSetupLink $link): string
    {
        // The link is built on APP_URL, which the test environment does not set to the origin the requests use.
        self::assertMatchesRegularExpression('~\Ahttps?://[^/#]+/guest-setup#token=[0-9a-f]{64}\z~', $link->url);
        $fragment = parse_url($link->url, PHP_URL_FRAGMENT);
        self::assertIsString($fragment);
        parse_str($fragment, $parameters);
        self::assertIsString($parameters['token'] ?? null);

        return $parameters['token'];
    }

    private function address(): string
    {
        return 'guest-' . bin2hex(random_bytes(8)) . '@baander.app';
    }

    /**
     * Registration options for the guest's passkey, and the authenticator's answer to them, as
     * the setup page sends them with the token.
     *
     * @return array{token: string, challengeKey: string, response: array<string, mixed>, name: string}
     */
    private function passkeyRegistration(User $guest, string $token, ?WebAuthnTestCredential $credential = null): array
    {
        $options = $this->send('POST', '/api/auth/guest-setup/passkey/options', json: ['token' => $token]);
        self::assertSame(200, $options->getStatusCode(), (string) $options->getContent());
        $data = json_decode((string) $options->getContent(), true, flags: JSON_THROW_ON_ERROR)['data'];
        $credential ??= new WebAuthnTestCredential($guest->getPublicId()->toString(), PasswordChangeOAuthKernel::RELYING_PARTY);
        $attestation = $credential->attest($data['options']['challenge'], self::ORIGIN);
        $standard = static fn (string $base64Url): string => base64_encode((string) base64_decode(strtr($base64Url, '-_', '+/'), true));

        return [
            'token' => $token,
            'challengeKey' => $data['challengeKey'],
            'response' => [
                ...$attestation,
                'rawId' => $standard($attestation['rawId']),
                'response' => array_map($standard, $attestation['response']),
            ],
            'name' => 'Guest phone',
        ];
    }

    /** @return array{array{accessToken: string, refreshToken: string}, SignedDpopProof} */
    private function setUpWithPasskey(User $guest, string $token, ?WebAuthnTestCredential $credential = null): array
    {
        return $this->completeSetup('/api/auth/guest-setup/passkey', $this->passkeyRegistration($guest, $token, $credential));
    }

    /** @return array{array{accessToken: string, refreshToken: string}, SignedDpopProof} */
    private function setUpWithPassword(string $token, string $address): array
    {
        return $this->completeSetup('/api/auth/guest-setup/password', ['token' => $token, 'email' => $address, 'password' => self::PASSWORD]);
    }

    /**
     * @param array<string, mixed> $json
     *
     * @return array{array{accessToken: string, refreshToken: string}, SignedDpopProof}
     */
    private function completeSetup(string $path, array $json): array
    {
        $key = new SignedDpopProof();
        $response = $this->send('POST', $path, json: $json, headers: [
            'DPoP' => $key->createWithNonce('POST', self::ORIGIN . $path, $this->nonce()),
        ]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $data = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['data'];

        return [['accessToken' => $data['accessToken'], 'refreshToken' => $data['refreshToken']], $key];
    }

    /**
     * Replaces the link the setup emailed with one whose token this test knows, then opens it
     * in the guest's session, as the verification page does.
     *
     * @param array{accessToken: string, refreshToken: string} $session
     */
    private function verifyAddress(User $guest, array $session, SignedDpopProof $key, string $address): void
    {
        $tokens = $this->kernel->getContainer()->get('oauth.acceptance.email_verification_tokens');
        self::assertInstanceOf(EmailVerificationTokenRepositoryInterface::class, $tokens);
        $token = bin2hex(random_bytes(32));
        $tokens->issue($guest->getId(), new Email($address), $token, new \DateTimeImmutable('+1 hour'));

        $verified = $this->send('POST', '/api/auth/email/verify', $session['accessToken'], $key, ['token' => $token]);
        self::assertSame(200, $verified->getStatusCode(), (string) $verified->getContent());
    }

    /**
     * @param array<string, mixed> $json
     *
     * @return array{process: resource, output: resource, application: string}
     */
    private function startSetup(string $path, array $json): array
    {
        $application = 'guest_setup_race_' . bin2hex(random_bytes(6));
        $output = tmpfile();
        self::assertIsResource($output);
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/Fixtures/Auth/guest-setup-race.php', self::$sharedDirectory, $application, $this->ip, $path, json_encode($json, JSON_THROW_ON_ERROR)],
            [0 => ['file', '/dev/null', 'r'], 1 => $output, 2 => $output],
            $pipes,
        );
        self::assertIsResource($process);

        return ['process' => $process, 'output' => $output, 'application' => $application];
    }

    /**
     * Waits until the child's session waits on a lock (pg_locks shows it ungranted) that this
     * test's open transaction holds. Checked while the child waits, never after a timeout.
     *
     * @param array{process: resource, output: resource, application: string} $child
     */
    private function awaitWaitOnThisSession(array $child): void
    {
        $holder = (int) $this->connection->fetchOne('SELECT pg_backend_pid()');
        $startupDeadline = microtime(true) + self::CHILD_STARTUP_SECONDS;
        $lockDeadline = null;
        while (true) {
            $this->observer()->executeQuery('SELECT pg_stat_clear_snapshot()')->free();
            $state = $this->observer()->fetchOne(
                "SELECT CASE WHEN EXISTS (
                    SELECT 1 FROM pg_locks l
                    WHERE l.pid = a.pid AND NOT l.granted AND ? = ANY (pg_blocking_pids(a.pid))
                 ) THEN 'blocked' ELSE 'started' END
                 FROM pg_stat_activity a WHERE a.application_name = ?",
                [$holder, $child['application']],
            );
            if ($state === 'blocked') {
                return;
            }
            // The child names its session after booting its production kernel; cold compilation is not lock-wait time.
            if ($state !== false && $lockDeadline === null) {
                $lockDeadline = microtime(true) + self::LOCK_WAIT_SECONDS;
            }
            $running = proc_get_status($child['process'])['running'];
            if (microtime(true) > ($lockDeadline ?? $startupDeadline) || !$running) {
                rewind($child['output']);
                $output = stream_get_contents($child['output']);
                if ($running) {
                    proc_terminate($child['process'], 9);
                }
                proc_close($child['process']);
                fclose($child['output']);
                $phase = $lockDeadline === null ? 'before registering its database session' : 'after registering its database session';
                self::fail('The child must wait on the lock this test holds (' . $phase . '): ' . $output);
            }
            usleep(5000);
        }
    }

    /**
     * @param array{process: resource, output: resource, application: string} $child
     *
     * @return array{status: int, body: mixed}
     */
    private function finish(array $child): array
    {
        $deadline = microtime(true) + 30;
        while (proc_get_status($child['process'])['running']) {
            if (microtime(true) > $deadline) {
                proc_terminate($child['process'], 9);
                self::fail('The child did not finish after this test committed.');
            }
            usleep(5000);
        }
        rewind($child['output']);
        $result = (string) stream_get_contents($child['output']);
        fclose($child['output']);
        self::assertSame(0, proc_close($child['process']), $result);
        $decoded = json_decode($result, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertIsInt($decoded['status'] ?? null, $result);

        /** @var array{status: int, body: mixed} $decoded */
        return $decoded;
    }

    private function observer(): Connection
    {
        if (!isset($this->observer)) {
            $url = getenv('OUTBOX_TEST_DATABASE_URL');
            self::assertIsString($url);
            $this->observer = DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse($url));
        }

        return $this->observer;
    }

    private function liveAccessTokens(User $user): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT count(*) FROM oauth_access_tokens WHERE user_id = ? AND NOT revoked',
            [$user->getId()->toString()],
        );
    }

    private function storedPasskeys(User $user): int
    {
        return (int) $this->connection->fetchOne('SELECT count(*) FROM passkeys WHERE user_id = ?', [$user->getId()->toString()]);
    }

    private function storedPasswordHash(User $user): ?string
    {
        $hash = $this->connection->fetchOne('SELECT password FROM users WHERE id = ?', [$user->getId()->toString()]);
        self::assertTrue($hash === null || is_string($hash));

        return $hash;
    }

    private function signIn(string $email, string $password): Response
    {
        $key = new SignedDpopProof();

        return $this->send('POST', '/api/auth/login', json: ['email' => $email, 'password' => $password], headers: [
            'DPoP' => $key->createWithNonce('POST', self::ORIGIN . '/api/auth/login', $this->nonce()),
        ]);
    }

    /** The login page's passkey sign-in: options for no particular account, then the assertion with a nonce-bearing proof. */
    private function passkeySignIn(WebAuthnTestCredential $credential, SignedDpopProof $key): Response
    {
        $options = $this->send('POST', '/api/auth/passkey/authenticate/options', json: []);
        self::assertSame(200, $options->getStatusCode(), (string) $options->getContent());
        $data = json_decode((string) $options->getContent(), true, flags: JSON_THROW_ON_ERROR)['data'];

        return $this->send('POST', '/api/auth/login/passkey', json: [
            'challengeKey' => $data['challengeKey'],
            'response' => $credential->assert($data['options']['challenge'], self::ORIGIN),
        ], headers: [
            'DPoP' => $key->createWithNonce('POST', self::ORIGIN . '/api/auth/login/passkey', $this->nonce()),
        ]);
    }

    private function refresh(string $refreshToken, SignedDpopProof $key): Response
    {
        return $this->send('POST', '/api/auth/refresh', json: ['refreshToken' => $refreshToken], headers: [
            'DPoP' => $key->createWithNonce('POST', self::ORIGIN . '/api/auth/refresh', $this->nonce()),
        ]);
    }

    private function me(string $accessToken, SignedDpopProof $key): Response
    {
        return $this->send('GET', '/api/auth/me', $accessToken, $key);
    }

    /** Nonces are single-use and endpoint-independent; a nonce-less proof yields a fresh challenge. */
    private function nonce(): string
    {
        $probe = new SignedDpopProof();
        $response = $this->send('POST', '/api/auth/refresh', json: ['refreshToken' => 'nonce-probe-' . bin2hex(random_bytes(8))], headers: [
            'DPoP' => $probe->create('POST', self::ORIGIN . '/api/auth/refresh', 'no-access-token'),
        ]);
        self::assertSame(400, $response->getStatusCode(), (string) $response->getContent());
        $nonce = $response->headers->get('DPoP-Nonce');
        self::assertIsString($nonce);

        return $nonce;
    }

    /**
     * @param array<string, mixed>|null $json
     * @param array<string, string> $headers
     */
    private function send(string $method, string $path, ?string $accessToken = null, ?SignedDpopProof $key = null, ?array $json = null, array $headers = []): Response
    {
        $server = ['REMOTE_ADDR' => $this->ip, 'HTTP_ACCEPT' => 'application/json'];
        if ($json !== null) {
            $server['CONTENT_TYPE'] = 'application/json';
        }
        $request = Request::create(self::ORIGIN . $path, $method, server: $server, content: $json === null ? null : json_encode($json, JSON_THROW_ON_ERROR));
        if ($accessToken !== null && $key !== null) {
            $request->headers->set('Authorization', 'DPoP ' . $accessToken);
            $request->headers->set('DPoP', $key->create($method, self::ORIGIN . $path, $accessToken));
        }
        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }
        $response = $this->kernel->handle($request);
        $this->kernel->terminate($request, $response);

        return $response;
    }
}
