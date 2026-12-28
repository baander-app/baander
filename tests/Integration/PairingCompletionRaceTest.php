<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Discovery\Application\Command\CompletePairingCommand;
use App\Discovery\Application\Command\CreatePairingCodeCommand;
use App\Discovery\Application\Command\RegisterServerCommand;
use App\Discovery\Domain\Model\PairingSession;
use App\Discovery\Domain\Model\ServerInstance;
use App\Discovery\Domain\ValueObject\AuthenticationMethod;
use App\Shared\Domain\Model\Email;
use App\Tests\Fixtures\Auth\SessionRequestRaces;
use App\Tests\Fixtures\Auth\SignedDpopProof;
use App\Tests\Fixtures\QuickPassword;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * A completion of a pairing code that reaches the code's session while another transaction
 * holds it, through the production firewall with real PostgreSQL and Redis. The session is
 * completed once, with one PairingCompleted event written in the completing transaction; a
 * completion that waited on the session's deletion or expiry is refused as an expired code.
 */
final class PairingCompletionRaceTest extends TestCase
{
    use SessionRequestRaces;

    private const string COMPLETION_EVENTS = "SELECT count(*) FROM domain_event_outbox WHERE event_name = 'discovery.pairing_completed' AND payload->>'pairing_id' = ?";

    private User $user;
    private ServerInstance $server;

    public static function tearDownAfterClass(): void
    {
        self::removeRaceDirectory();
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        $this->bootRaceKernel();
        $address = new Email('pairing-race-' . (random_bytes(8) |> bin2hex(...)) . '@baander.app');
        $this->user = User::createByOperator($address, QuickPassword::hash(self::PASSWORD), 'Pairing user', ['ROLE_USER']);
        $users = $this->kernel->getContainer()->get('oauth.acceptance.users');
        self::assertInstanceOf(UserRepositoryInterface::class, $users);
        $users->save($this->user);
        $server = $this->handle(new RegisterServerCommand('https://pairing-race-' . (random_bytes(6) |> bin2hex(...)) . '.baander.app', 'Home Server', '1.0.0'));
        self::assertInstanceOf(ServerInstance::class, $server);
        $this->server = $server;
    }

    protected function tearDown(): void
    {
        // The production kernel's writes commit outside any test transaction; durable events have
        // no foreign key and leave with the server and the account that produced them.
        if (isset($this->server)) {
            $serverId = $this->server->getId()->toString();
            $this->connection->executeStatement("DELETE FROM domain_event_outbox WHERE payload->>'server_id' = ?", [$serverId]);
            // Its pairing sessions cascade.
            $this->connection->executeStatement('DELETE FROM server_instances WHERE id = ?', [$serverId]);
        }
        if (isset($this->user)) {
            $userId = $this->user->getId()->toString();
            $this->connection->executeStatement("DELETE FROM domain_event_outbox WHERE payload->>'user_id' = ?", [$userId]);
            $this->connection->executeStatement('DELETE FROM oauth_access_tokens WHERE user_id = ?', [$userId]);
            $this->connection->executeStatement('DELETE FROM users WHERE id = ?', [$userId]);
        }
        $this->shutDownRaceKernel();
        parent::tearDown();
    }

    /**
     * The second completion waits on the first, which this test holds open, and then answers as
     * a repeat: both callers get the server URL, and the session keeps the first completion's
     * time and its one event, which the first completion wrote inside its transaction.
     */
    public function testTwoCompletionsOfOneCodeRecordOneCompletionAndOneEvent(): void
    {
        $pairing = $this->createPairing();
        [$session, , $keyPath] = $this->signInWithExportedKey($this->user);
        $completedAt = null;

        $answer = $this->raceAgainst(
            function () use ($pairing, &$completedAt): void {
                $first = $this->handle(new CompletePairingCommand($pairing->getPairingCode()->toString(), $this->server->getPublicId()));
                self::assertInstanceOf(PairingSession::class, $first);
                self::assertSame($this->server->getServerUrl(), $first->getServerUrl());
                $completedAt = $this->storedCompletedAt($pairing);
                self::assertSame(1, $this->completionEvents($pairing), 'The completion records its event in its transaction.');
                self::assertSame(0, (int) $this->observer()->fetchOne(self::COMPLETION_EVENTS, [$pairing->getId()->toString()]), 'The event commits with the completion.');
            },
            fn (): array => $this->startSessionRequest($keyPath, $session['accessToken'], 'POST', '/api/discovery/complete-pairing', $this->completion($pairing)),
        );

        self::assertSame(200, $answer['status'], json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertSame(['serverUrl' => $this->server->getServerUrl()], $answer['body']['data'] ?? null);
        self::assertSame(1, $this->completionEvents($pairing), 'One completion records one event.');
        self::assertNotNull($completedAt);
        self::assertSame($completedAt, $this->storedCompletedAt($pairing), 'The session keeps the first completion\'s time.');
    }

    /** A completion that waited while the session was deleted, as the expiry sweep deletes it, is refused. */
    public function testACompletionThatWaitedOnTheSessionsDeletionIsRefused(): void
    {
        $pairing = $this->createPairing();
        [$session, , $keyPath] = $this->signInWithExportedKey($this->user);

        $answer = $this->raceAgainst(
            fn (): int|string => $this->connection->executeStatement('DELETE FROM pairing_sessions WHERE id = ?', [$pairing->getId()->toString()]),
            fn (): array => $this->startSessionRequest($keyPath, $session['accessToken'], 'POST', '/api/discovery/complete-pairing', $this->completion($pairing)),
        );

        self::assertSame(404, $answer['status'], json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertSame(0, $this->completionEvents($pairing));
    }

    /** A completion that waited while the session's expiry moved into the past is refused as an expired code. */
    public function testACompletionThatWaitedPastTheSessionsExpiryIsRefused(): void
    {
        $pairing = $this->createPairing();
        [$session, , $keyPath] = $this->signInWithExportedKey($this->user);

        $answer = $this->raceAgainst(
            fn (): int|string => $this->connection->executeStatement(
                "UPDATE pairing_sessions SET expires_at = now() - interval '1 minute' WHERE id = ?",
                [$pairing->getId()->toString()],
            ),
            fn (): array => $this->startSessionRequest($keyPath, $session['accessToken'], 'POST', '/api/discovery/complete-pairing', $this->completion($pairing)),
        );

        self::assertSame(404, $answer['status'], json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertNull($this->storedCompletedAt($pairing));
        self::assertSame(0, $this->completionEvents($pairing));
    }

    public function testARepeatCompletionAfterTheFirstCommittedRecordsNoSecondEvent(): void
    {
        $pairing = $this->createPairing();
        $key = new SignedDpopProof();
        $session = $this->signIn($this->user, $key);

        foreach (['first', 'repeat'] as $attempt) {
            $response = $this->send('POST', '/api/discovery/complete-pairing', $session['accessToken'], $key, $this->completion($pairing));
            self::assertSame(200, $response->getStatusCode(), $attempt . ': ' . $response->getContent());
            $decoded = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(['serverUrl' => $this->server->getServerUrl()], $decoded['data'] ?? null, $attempt);
        }

        self::assertSame(1, $this->completionEvents($pairing));
    }

    private function handle(object $command): mixed
    {
        return $this->bus()->dispatch($command)->last(HandledStamp::class)?->getResult();
    }

    private function createPairing(): PairingSession
    {
        $pairing = $this->handle(new CreatePairingCodeCommand($this->server->getPublicId(), AuthenticationMethod::ServerCode));
        self::assertInstanceOf(PairingSession::class, $pairing);

        return $pairing;
    }

    /** @return array{pairingCode: string, serverPublicId: string} */
    private function completion(PairingSession $pairing): array
    {
        return ['pairingCode' => $pairing->getPairingCode()->toString(), 'serverPublicId' => $this->server->getPublicId()->toString()];
    }

    private function storedCompletedAt(PairingSession $pairing): ?string
    {
        $completedAt = $this->connection->fetchOne('SELECT completed_at FROM pairing_sessions WHERE id = ?', [$pairing->getId()->toString()]);
        self::assertTrue($completedAt === null || is_string($completedAt), 'The session is stored.');

        return $completedAt;
    }

    private function completionEvents(PairingSession $pairing): int
    {
        return (int) $this->connection->fetchOne(self::COMPLETION_EVENTS, [$pairing->getId()->toString()]);
    }
}
