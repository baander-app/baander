<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Auth\Domain\Model\User;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoEntity;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Party\Domain\Event\PartyJoinRequestSettled;
use App\Party\Domain\Event\PartyJoinRequested;
use App\Shared\Domain\Model\PublicId;
use App\Tests\Functional\Party\PartyFixtures;
use App\Tests\Functional\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * A signed-in user with a party's link who holds no invitation asks to join; the host admits the
 * request, which invites them, or declines it, which bars them. A request stays pending for
 * fifteen minutes or until the party ends, and its asker may withdraw it.
 *
 * The party here has its host, one member who was invited and joined, and an asker who is
 * neither invited nor a member.
 */
final class PartyJoinRequestTest extends TestCase
{
    use PartyFixtures;

    private const URI = '/api/party/sessions/';
    private const MISSING = '{"error":{"message":"Resource not found.","code":404}}';

    private LibraryEntity $library;
    private VideoEntity $video;
    private User $host;
    private User $member;
    private User $asker;
    private string $party;

    /** @var list<string> each request event the host's or asker's sockets were sent, as the event's name and its outcome */
    private array $told = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->library = $this->library();
        $this->video = $this->video($this->library);
        $this->host = $this->viewer($this->library);
        $this->member = $this->viewer($this->library);
        $this->asker = $this->createTestUser(name: 'Kaj Mortensen');
        $this->party = $this->createParty($this->host, $this->video);
        $this->invite($this->host, $this->member, $this->party);
        $this->join($this->member, $this->party);

        $dispatcher = self::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $dispatcher->addListener(PartyJoinRequested::class, function (): void {
            $this->told[] = 'requested';
        });
        $dispatcher->addListener(PartyJoinRequestSettled::class, function (PartyJoinRequestSettled $event): void {
            $this->told[] = $event->getOutcome()->value;
        });
    }

    public function testACallerWhoIsNotSignedInIsUnauthorized(): void
    {
        foreach ($this->routes($this->party, $this->asker) as [$method, $uri]) {
            $this->assertJsonResponse($this->anonymousRequest($method, $uri), 401);
        }
    }

    public function testAnAskerWaitsFifteenMinutesWhileTheHostSeesTheRequest(): void
    {
        $preview = $this->ask($this->asker);

        self::assertSame('requested', $preview['status']);
        $expiresAt = new \DateTimeImmutable($preview['requestExpiresAt']);
        self::assertEqualsWithDelta(time() + 900, $expiresAt->getTimestamp(), 60);
        self::assertSame(['requested'], $this->told);

        $requests = $this->requests($this->host);
        self::assertCount(1, $requests);
        self::assertSame(['userId', 'displayName', 'requestedAt', 'expiresAt'], array_keys($requests[0]));
        self::assertSame($this->asker->getPublicId()->toString(), $requests[0]['userId']);
        self::assertSame('Kaj Mortensen', $requests[0]['displayName']);
        self::assertSame($preview['requestExpiresAt'], $requests[0]['expiresAt']);
        self::assertStringNotContainsString((string) $this->asker->getEmail(), (string) $this->listRequests($this->host)->getContent());
    }

    public function testAskingAgainKeepsTheFirstRequestAndTellsTheHostOnce(): void
    {
        $first = $this->ask($this->asker);

        $again = $this->ask($this->asker);

        self::assertSame($first['requestExpiresAt'], $again['requestExpiresAt']);
        self::assertCount(1, $this->requests($this->host));
        self::assertSame(['requested'], $this->told);
    }

    public function testTheAskerWithdrawsTheRequestAndMayAskAgain(): void
    {
        $this->ask($this->asker);

        $this->assertNoContent($this->authenticatedRequest('DELETE', $this->requestsUri() . 'me', $this->asker));

        self::assertSame([], $this->requests($this->host));
        self::assertSame('can_ask', $this->preview($this->asker)['status']);
        self::assertSame(['requested', 'cancelled'], $this->told);
        $this->assertNoContent($this->authenticatedRequest('DELETE', $this->requestsUri() . 'me', $this->asker));
        self::assertSame(['requested', 'cancelled'], $this->told, 'Withdrawing no request tells nobody.');
        self::assertSame('requested', $this->ask($this->asker)['status']);
    }

    public function testARequestLapsesAfterFifteenMinutesAndMayBeMadeAgain(): void
    {
        $this->ask($this->asker);
        $this->ageRequests('16 minutes');

        self::assertSame([], $this->requests($this->host));
        self::assertSame('can_ask', $this->preview($this->asker)['status']);
        $this->assertJsonResponse($this->answer($this->host, $this->asker, 'admit'), 404);

        $preview = $this->ask($this->asker);

        self::assertSame('requested', $preview['status']);
        self::assertEqualsWithDelta(time() + 900, new \DateTimeImmutable($preview['requestExpiresAt'])->getTimestamp(), 60);
        self::assertCount(1, $this->requests($this->host));
    }

    public function testTheHostAdmitsARequestAndTheAskerJoinsFromTheLink(): void
    {
        $this->ask($this->asker);

        $this->assertNoContent($this->answer($this->host, $this->asker, 'admit'));

        self::assertSame([], $this->requests($this->host));
        self::assertSame('invited', $this->preview($this->asker)['status']);
        self::assertSame(['requested', 'admitted'], $this->told);
        self::assertSame(
            [['party.invited', true]],
            $this->invitationEvents($this->asker),
            'The admission goes to the outbox for the asker\'s Party notification.',
        );
        $joined = $this->join($this->asker, $this->party);
        self::assertSame('member', $joined['role']);
    }

    public function testAFullPartyAdmitsNobodyAndTheRequestStaysPending(): void
    {
        $this->assertJsonResponse($this->authenticatedRequest('DELETE', self::URI . $this->party, $this->host), 200);
        $this->party = $this->createParty($this->host, $this->video, maxMembers: 2);
        $this->invite($this->host, $this->member, $this->party);
        $this->join($this->member, $this->party);
        $this->ask($this->asker);

        $refused = $this->assertJsonResponse($this->answer($this->host, $this->asker, 'admit'), 409, 'error')['error'];

        self::assertSame(['reason' => 'party_full'], $refused['details']);
        self::assertCount(1, $this->requests($this->host));
        self::assertSame('requested', $this->preview($this->asker)['status']);
    }

    public function testADeclinedAskerIsBarredUntilTheHostInvitesThem(): void
    {
        $this->ask($this->asker);

        $this->assertNoContent($this->answer($this->host, $this->asker, 'decline'));

        self::assertSame([], $this->requests($this->host));
        self::assertSame(['requested', 'declined'], $this->told);
        $preview = $this->preview($this->asker);
        self::assertSame(['barred', 'declined_by_host'], [$preview['status'], $preview['barSource']]);
        $refused = $this->assertJsonResponse($this->authenticatedRequest('POST', $this->requestsUri(), $this->asker), 409, 'error')['error'];
        self::assertSame(['reason' => 'party_join_declined'], $refused['details']);
        $joinRefused = $this->assertJsonResponse($this->authenticatedRequest('POST', self::URI . $this->party . '/join', $this->asker), 409, 'error')['error'];
        self::assertSame(['reason' => 'party_join_declined'], $joinRefused['details']);

        $this->invite($this->host, $this->asker, $this->party);

        self::assertSame('invited', $this->preview($this->asker)['status']);
        self::assertSame('member', $this->join($this->asker, $this->party)['role']);
    }

    public function testInvitingAnAskerAdmitsTheRequest(): void
    {
        $this->ask($this->asker);

        $this->invite($this->host, $this->asker, $this->party);

        self::assertSame([], $this->requests($this->host));
        self::assertSame(['requested', 'admitted'], $this->told);
        self::assertSame([['party.invited', true]], $this->invitationEvents($this->asker));
    }

    public function testAnEndedPartyTakesNoRequestAndListsNone(): void
    {
        $this->ask($this->asker);
        $this->assertJsonResponse($this->authenticatedRequest('DELETE', self::URI . $this->party, $this->host), 200);

        self::assertSame([], $this->requests($this->host));
        self::assertSame('ended', $this->preview($this->asker)['status']);
        $refused = $this->assertJsonResponse($this->authenticatedRequest('POST', $this->requestsUri(), $this->asker), 409, 'error')['error'];
        self::assertSame(['reason' => 'party_ended'], $refused['details']);
        $answer = $this->assertJsonResponse($this->answer($this->host, $this->asker, 'admit'), 409, 'error')['error'];
        self::assertSame(['reason' => 'party_ended'], $answer['details']);
    }

    public function testAMemberOrInvitedUserWhoAsksIsToldTheyMayJoin(): void
    {
        self::assertSame('member', $this->ask($this->member)['status']);
        $this->invite($this->host, $this->asker, $this->party);
        self::assertSame('invited', $this->ask($this->asker)['status']);

        self::assertSame([], $this->requests($this->host));
        self::assertSame([], $this->told);
    }

    public function testAMemberWhoIsNotTheHostIsForbiddenToReadOrAnswerRequests(): void
    {
        $this->ask($this->asker);

        $this->assertJsonResponse($this->listRequests($this->member), 403);
        $this->assertJsonResponse($this->answer($this->member, $this->asker, 'admit'), 403);
        $this->assertJsonResponse($this->answer($this->member, $this->asker, 'decline'), 403);

        self::assertCount(1, $this->requests($this->host));
    }

    public function testAUserWhoIsNotAMemberIsAnsweredAsForAPartyThatDoesNotExist(): void
    {
        $outsider = $this->viewer($this->library);
        $this->ask($this->asker);
        $unknown = new PublicId()->toString();

        foreach ([
            ['GET', $this->requestsUri(), $this->requestsUri($unknown)],
            ['POST', $this->requestsUri() . $this->asker->getPublicId()->toString() . '/admit', $this->requestsUri($unknown) . $this->asker->getPublicId()->toString() . '/admit'],
            ['POST', $this->requestsUri() . $this->asker->getPublicId()->toString() . '/decline', $this->requestsUri($unknown) . $this->asker->getPublicId()->toString() . '/decline'],
        ] as [$method, $hidden, $missing]) {
            foreach ([$outsider, $this->asker] as $caller) {
                $answer = $this->authenticatedRequest($method, $hidden, $caller);

                self::assertSame(404, $answer->getStatusCode(), $method . ' ' . $hidden);
                self::assertSame(self::MISSING, $answer->getContent());
                self::assertSame($this->authenticatedRequest($method, $missing, $caller)->getContent(), $answer->getContent());
            }
        }
        self::assertCount(1, $this->requests($this->host));
    }

    public function testAnAskOrWithdrawalForAnUnknownPartyIsNotFound(): void
    {
        $unknown = new PublicId()->toString();

        foreach ([['POST', $this->requestsUri($unknown)], ['DELETE', $this->requestsUri($unknown) . 'me']] as [$method, $uri]) {
            $answer = $this->authenticatedRequest($method, $uri, $this->asker);

            self::assertSame(404, $answer->getStatusCode(), $method . ' ' . $uri);
            self::assertSame(self::MISSING, $answer->getContent());
        }
    }

    /** @return array<string, mixed> the party's link preview the caller's ask answers with */
    private function ask(User $caller): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('POST', $this->requestsUri(), $caller), 200, 'data')['data'];
    }

    /** @return array<string, mixed> */
    private function preview(User $caller): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('GET', self::URI . $this->party . '/preview', $caller), 200, 'data')['data'];
    }

    private function answer(User $caller, User $asker, string $answer): Response
    {
        return $this->authenticatedRequest('POST', $this->requestsUri() . $asker->getPublicId()->toString() . '/' . $answer, $caller);
    }

    private function listRequests(User $caller): Response
    {
        return $this->authenticatedRequest('GET', $this->requestsUri(), $caller);
    }

    /** @return list<array<string, mixed>> the pending requests as the host reads them */
    private function requests(User $host): array
    {
        return $this->assertJsonResponse($this->listRequests($host), 200, 'data')['data'];
    }

    private function requestsUri(?string $party = null): string
    {
        return self::URI . ($party ?? $this->party) . '/requests/';
    }

    /** @return list<array{string, string}> the method and URI of each request route */
    private function routes(string $party, User $asker): array
    {
        $requests = $this->requestsUri($party);

        return [
            ['POST', $requests],
            ['DELETE', $requests . 'me'],
            ['GET', $requests],
            ['POST', $requests . $asker->getPublicId()->toString() . '/admit'],
            ['POST', $requests . $asker->getPublicId()->toString() . '/decline'],
        ];
    }

    private function ageRequests(string $age): void
    {
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE party_join_requests SET created_at = created_at - CAST(:age AS interval)',
            ['age' => $age],
        );
        $this->entityManager->clear();
    }

    /** @return list<array{string, bool}> each recorded invitation event for the user, as its name and whether it admits a request */
    private function invitationEvents(User $user): array
    {
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            "SELECT event_name, payload->>'admitted' AS admitted FROM domain_event_outbox WHERE event_name = 'party.invited' AND payload->>'user_id' = :user ORDER BY id",
            ['user' => $user->getId()->toString()],
        );

        return array_map(static fn (array $row): array => [(string) $row['event_name'], $row['admitted'] === 'true'], $rows);
    }

    private function assertNoContent(Response $response): void
    {
        self::assertSame(204, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('', $response->getContent());
    }
}
