<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Auth\Domain\Model\User;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoEntity;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Notification\Application\DTO\CreateNotificationCommand;
use App\Notification\Application\DTO\SeedDefaultPreferencesCommand;
use App\Notification\Domain\Repository\NotificationPreferenceRepositoryInterface;
use App\Notification\Domain\ValueObject\NotificationCategory;
use App\Notification\Domain\ValueObject\NotificationChannel;
use App\Party\Application\Command\RemovePartyMemberCommand;
use App\Party\Domain\Event\MemberLeft;
use App\Party\Domain\Event\PartyInvitationIssued;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Functional\Party\PartyFixtures;
use App\Tests\Functional\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A party's host invites users to it, takes them out again and lists who is invited. A member
 * who is not the host is forbidden all three, and a signed-in user who is not a member is
 * answered as for a party that does not exist. A new invitation to a running party gives the
 * invited user a Party notification, and taking out a member bars them until the host invites
 * them again; an administrator's removal no host can lift. An invited user may decline, which
 * bars nobody: they can still join, and the host can invite them again.
 *
 * The party here has its host, one member who was invited and joined, and an outsider who is
 * neither invited nor a member.
 */
final class PartyInvitationTest extends TestCase
{
    use PartyFixtures;

    private const URI = '/api/party/sessions/';
    private const MISSING = '{"error":{"message":"Resource not found.","code":404}}';

    private LibraryEntity $library;
    private VideoEntity $video;
    private User $host;
    private User $member;
    private User $outsider;
    private string $party;

    /** @var list<string> the IDs of the users the party's room was told have left */
    private array $left = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->library = $this->library();
        $this->video = $this->video($this->library);
        $this->host = $this->viewer($this->library);
        $this->member = $this->viewer($this->library);
        $this->outsider = $this->viewer($this->library);
        $this->party = $this->createParty($this->host, $this->video);
        $this->assertNoContent($this->invite($this->host, $this->member));
        $this->join($this->member, $this->party);

        $dispatcher = self::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $dispatcher->addListener(MemberLeft::class, function (MemberLeft $event): void {
            $this->left[] = $event->getUserId()->toString();
        });
    }

    public function testACallerWhoIsNotSignedInIsUnauthorized(): void
    {
        foreach ($this->routes($this->party, $this->outsider->getPublicId()) as [$method, $uri]) {
            $this->assertJsonResponse($this->anonymousRequest($method, $uri), 401);
        }
    }

    public function testCreatingAPartyGivesItsCreatorAnInvitation(): void
    {
        $party = $this->createParty($this->outsider, $this->video);

        self::assertSame([$this->outsider->getPublicId()->toString()], $this->invited($this->outsider, $party));
    }

    public function testTheHostInvitesAUserAndARepeatedInviteKeepsTheFirstInvitation(): void
    {
        $this->assertNoContent($this->invite($this->host, $this->outsider));
        $first = $this->storedInvitations($this->outsider);
        self::assertCount(1, $first);

        $this->assertNoContent($this->invite($this->host, $this->outsider));

        self::assertSame($first, $this->storedInvitations($this->outsider), 'The first invitation stands, with the time it was made.');
        self::assertSame($this->publicIds($this->host, $this->member, $this->outsider), $this->invited($this->host));
    }

    public function testAMemberWhoIsNotTheHostIsForbiddenEveryInvitationRoute(): void
    {
        $this->assertJsonResponse($this->invite($this->member, $this->outsider), 403);
        $this->assertJsonResponse($this->revoke($this->member, $this->host), 403);
        $this->assertJsonResponse($this->listInvitations($this->member), 403);

        self::assertSame($this->publicIds($this->host, $this->member), $this->invited($this->host));
        self::assertEqualsCanonicalizing($this->publicIds($this->host, $this->member), $this->members($this->host));
        self::assertSame([], $this->left);
    }

    /** @return iterable<string, array{bool}> whether the host has invited the caller */
    public static function callersWhoAreNotMembers(): iterable
    {
        yield 'a user who is not invited' => [false];
        // An invitation alone shows nothing of the party: only joining it does.
        yield 'an invited user who has not joined' => [true];
    }

    #[DataProvider('callersWhoAreNotMembers')]
    public function testASignedInUserWhoIsNotAMemberIsAnsweredAsForAPartyThatDoesNotExist(bool $invited): void
    {
        if ($invited) {
            $this->assertNoContent($this->invite($this->host, $this->outsider));
        }
        $before = $this->invited($this->host);

        $this->assertAnsweredAsForAMissingParty($this->outsider, $this->member->getPublicId());

        self::assertSame($before, $this->invited($this->host));
        self::assertEqualsCanonicalizing($this->publicIds($this->host, $this->member), $this->members($this->host));
        self::assertSame([], $this->left);
    }

    public function testOnlyTheHostLearnsThatNoUserHasAPublicId(): void
    {
        $unknown = new PublicId();

        foreach ([$this->invite($this->host, $unknown), $this->revoke($this->host, $unknown)] as $response) {
            self::assertSame('User not found.', $this->assertJsonResponse($response, 404, 'error')['error']['message']);
        }

        // The same answer as for a user who exists, so it does not say which public IDs are users.
        $this->assertJsonResponse($this->invite($this->member, $unknown), 403);
        $this->assertJsonResponse($this->revoke($this->member, $unknown), 403);
    }

    public function testTheHostCanNeitherInviteNorRevokeThemself(): void
    {
        $this->assertJsonResponse($this->invite($this->host, $this->host), 422);
        $this->assertJsonResponse($this->revoke($this->host, $this->host), 422);

        self::assertSame($this->publicIds($this->host, $this->member), $this->invited($this->host));
        self::assertEqualsCanonicalizing($this->publicIds($this->host, $this->member), $this->members($this->host));
        self::assertSame([], $this->left);
    }

    public function testRevokingAUserWhoWasNeverInvitedChangesNothingAndTellsNobody(): void
    {
        $this->assertNoContent($this->revoke($this->host, $this->outsider));

        self::assertSame($this->publicIds($this->host, $this->member), $this->invited($this->host));
        self::assertEqualsCanonicalizing($this->publicIds($this->host, $this->member), $this->members($this->host));
        self::assertSame([], $this->left);
    }

    public function testRevokingAnInvitedUserWhoHasNotJoinedRemovesTheInvitationAndTellsNobody(): void
    {
        $this->assertNoContent($this->invite($this->host, $this->outsider));
        // The revoke finds the invitation in the database, as a request of its own does.
        $this->entityManager->clear();

        $this->assertNoContent($this->revoke($this->host, $this->outsider));

        self::assertSame($this->publicIds($this->host, $this->member), $this->invited($this->host));
        self::assertSame([], $this->left);
    }

    public function testRevokingAJoinedMemberRemovesTheirInvitationEndsTheirParticipationAndTheRoomHearsThemLeaveOnce(): void
    {
        // The revoke finds the invitation and the participation in the database, as a request of its own does.
        $this->entityManager->clear();

        $this->assertNoContent($this->revoke($this->host, $this->member));

        self::assertSame($this->publicIds($this->host), $this->invited($this->host));
        self::assertSame($this->publicIds($this->host), $this->members($this->host));
        self::assertSame([$this->member->getId()->toString()], $this->left);
        self::assertSame(['removed'], $this->leaveReasons($this->member), 'The participation stays, ended as a removal.');
        $this->assertAnsweredAsForAMissingParty($this->member, $this->host->getPublicId());

        $this->assertNoContent($this->revoke($this->host, $this->member));
        self::assertSame([$this->member->getId()->toString()], $this->left, 'A user who is no longer a member does not leave again.');
    }

    public function testRevokingAnInvitationThatWasNotAcceptedLeavesNoBarAndTheUserMayAsk(): void
    {
        $this->assertNoContent($this->invite($this->host, $this->outsider));

        $this->assertNoContent($this->revoke($this->host, $this->outsider));

        self::assertSame([], $this->barSources());
        $asked = $this->assertJsonResponse($this->authenticatedRequest('POST', self::URI . $this->party . '/requests/', $this->outsider), 200, 'data')['data'];
        self::assertSame('requested', $asked['status']);
    }

    public function testRevokingAMemberBarsThemAndTheHostsInvitationLiftsTheBar(): void
    {
        $this->assertNoContent($this->revoke($this->host, $this->member));
        self::assertSame([$this->member->getId()->toString() => 'removed_by_host'], $this->barSources());

        $this->assertNoContent($this->invite($this->host, $this->member));

        self::assertSame([], $this->barSources());
        self::assertSame('member', $this->join($this->member, $this->party)['role']);
    }

    public function testAnAdministratorsRemovalBarsTheMemberAndNoHostCanInviteThemBack(): void
    {
        $administrator = $this->createSuperAdminUser();
        $bus = self::getContainer()->get(MessageBusInterface::class);
        self::assertInstanceOf(MessageBusInterface::class, $bus);

        $bus->dispatch(new RemovePartyMemberCommand($this->partyId(), $administrator->getId(), $this->member->getPublicId(), byAdministrator: true));

        self::assertSame(['removed_by_administrator'], $this->leaveReasons($this->member));
        self::assertSame([$this->member->getId()->toString()], $this->left);
        $refused = $this->assertJsonResponse($this->invite($this->host, $this->member), 409, 'error')['error'];
        self::assertSame(['reason' => 'party_invitee_removed_by_administrator'], $refused['details']);
        self::assertSame($this->publicIds($this->host), $this->invited($this->host));
        $preview = $this->assertJsonResponse($this->authenticatedRequest('GET', self::URI . $this->party . '/preview', $this->member), 200, 'data')['data'];
        self::assertSame(['barred', 'removed_by_administrator'], [$preview['status'], $preview['barSource']]);
        foreach (['/join', '/requests/'] as $path) {
            $answer = $this->assertJsonResponse($this->authenticatedRequest('POST', self::URI . $this->party . $path, $this->member), 409, 'error')['error'];
            self::assertSame(['reason' => 'party_removed_by_administrator'], $answer['details'], $path);
        }
    }

    public function testANewInvitationToARunningPartyGivesTheUserAPartyNotification(): void
    {
        $bus = self::getContainer()->get(MessageBusInterface::class);
        self::assertInstanceOf(MessageBusInterface::class, $bus);
        // The preferences a registration seeds, which the test's users do not get.
        $bus->dispatch(new SeedDefaultPreferencesCommand($this->outsider->getId()));
        $this->assertNoContent($this->invite($this->host, $this->outsider));
        $this->assertNoContent($this->invite($this->host, $this->outsider));

        $recorded = $this->recordedInvitations($this->outsider);
        self::assertCount(1, $recorded, 'A repeated invite tells nobody again.');
        $payload = $recorded[0];
        self::assertSame($this->party, $payload['party_id']);
        self::assertSame('watch_party', $payload['kind']);
        self::assertSame($this->host->getName(), $payload['host_name']);
        self::assertFalse($payload['admitted']);

        // What the notification bridge dispatches once the outbox relays the event.
        $bus->dispatch(new CreateNotificationCommand(PartyInvitationIssued::class, $payload, 'party.invited'));

        $connection = $this->entityManager->getConnection();
        $notification = $connection->fetchAssociative(
            'SELECT category, event_type, title, body, reference_data FROM notifications WHERE user_id = ?',
            [$this->outsider->getId()->toString()],
        );
        self::assertIsArray($notification);
        self::assertSame(['party', 'party.invited', 'Party invitation'], [$notification['category'], $notification['event_type'], $notification['title']]);
        self::assertSame($this->host->getName() . ' invited you to their watch party.', $notification['body']);
        self::assertSame(['party_id' => $this->party], json_decode((string) $notification['reference_data'], true));
        self::assertSame(1, (int) $connection->fetchOne(
            "SELECT count(*) FROM domain_event_outbox_delivery WHERE channel = 'push' AND strpos(payload, ?) > 0",
            [$this->outsider->getId()->toString()],
        ));
        // The delivery handlers apply the preferences: a Party notification goes out by push, not by email.
        $preferences = self::getContainer()->get(NotificationPreferenceRepositoryInterface::class);
        self::assertInstanceOf(NotificationPreferenceRepositoryInterface::class, $preferences);
        self::assertTrue($preferences->isEnabled($this->outsider->getId(), NotificationCategory::Party, NotificationChannel::Push));
        self::assertFalse($preferences->isEnabled($this->outsider->getId(), NotificationCategory::Party, NotificationChannel::Email));
    }

    public function testAnInvitedUserWhoDeclinesTwiceNoLongerHasThePartyOnTheirListAndMayStillJoin(): void
    {
        $this->assertNoContent($this->invite($this->host, $this->outsider));
        self::assertSame([$this->party], $this->pending($this->outsider));
        self::assertSame(['invited', 'open'], $this->standing($this->outsider));

        $this->assertNoContent($this->decline($this->outsider));
        $declined = $this->invitationOf($this->outsider);
        $this->assertNoContent($this->decline($this->outsider));

        self::assertSame([], $this->pending($this->outsider));
        self::assertSame(['invited', 'declined'], $this->standing($this->outsider));
        self::assertIsString($declined['declinedAt']);
        self::assertSame($declined, $this->invitationOf($this->outsider), 'The first answer stands.');

        self::assertSame('member', $this->join($this->outsider, $this->party)['role']);

        self::assertSame([null, true], [$this->invitationOf($this->outsider)['declinedAt'], $this->invitationOf($this->outsider)['inParty']]);
        $this->assertJsonResponse($this->authenticatedRequest('POST', self::URI . $this->party . '/leave', $this->outsider), 200);
        self::assertSame([$this->party], $this->pending($this->outsider), 'Joining took the decline back.');
        self::assertFalse($this->invitationOf($this->outsider)['inParty']);

        // Who has left is waited for again, so taking the invitation back is no removal.
        $this->assertNoContent($this->authenticatedRequest('DELETE', $this->invitationUri($this->outsider, $this->party) . '?unlessJoined=true', $this->host));
        self::assertSame([], array_intersect($this->publicIds($this->outsider), $this->invited($this->host)));
    }

    public function testAnInviteAfterADeclineHeadsTheUsersListAndTellsThemOnceMore(): void
    {
        $laterHost = $this->viewer($this->library);
        $later = $this->createParty($laterHost, $this->video);
        $this->assertNoContent($this->invite($this->host, $this->outsider));
        $this->assertNoContent($this->decline($this->outsider));
        $this->assertNoContent($this->authenticatedRequest('PUT', $this->invitationUri($this->outsider, $later), $laterHost));
        $this->entityManager->getConnection()->executeStatement("UPDATE party_invitations SET created_at = created_at - interval '1 minute'");

        $this->assertNoContent($this->invite($this->host, $this->outsider));
        $this->assertNoContent($this->invite($this->host, $this->outsider));

        self::assertSame([$this->party, $later], $this->pending($this->outsider));
        self::assertNull($this->invitationOf($this->outsider)['declinedAt']);
        self::assertSame([$this->party, $later, $this->party], array_column($this->recordedInvitations($this->outsider), 'party_id'));
    }

    public function testDecliningChangesNothingWithoutAPendingInvitationToARunningParty(): void
    {
        $this->assertNoContent($this->decline($this->outsider));
        self::assertSame(['can_ask', null], $this->standing($this->outsider));

        $this->assertNoContent($this->decline($this->member));
        self::assertSame([null, true], [$this->invitationOf($this->member)['declinedAt'], $this->invitationOf($this->member)['inParty']]);

        $this->assertNoContent($this->invite($this->host, $this->outsider));
        $this->assertJsonResponse($this->authenticatedRequest('DELETE', self::URI . $this->party, $this->host), 200);
        $this->assertNoContent($this->decline($this->outsider));
        self::assertNull($this->invitationOf($this->outsider)['declinedAt']);

        self::assertSame(self::MISSING, $this->authenticatedRequest('DELETE', self::URI . 'invitations/' . new PublicId()->toString(), $this->outsider)->getContent());
        $this->assertJsonResponse($this->anonymousRequest('DELETE', self::URI . 'invitations/' . $this->party), 401);
    }

    public function testAWithdrawalFromAnOutdatedListLeavesAUserWhoJoinedMeanwhileInTheParty(): void
    {
        $spare = '?unlessJoined=1';
        $refused = $this->authenticatedRequest('DELETE', $this->invitationUri($this->member, $this->party) . $spare, $this->host);

        self::assertSame(['reason' => 'party_invitee_joined'], $this->assertJsonResponse($refused, 409, 'error')['error']['details']);
        self::assertSame($this->publicIds($this->host, $this->member), $this->invited($this->host));
        self::assertEqualsCanonicalizing($this->publicIds($this->host, $this->member), $this->members($this->host));
        self::assertSame([], $this->barSources());

        $this->assertNoContent($this->invite($this->host, $this->outsider));
        $this->assertNoContent($this->authenticatedRequest('DELETE', $this->invitationUri($this->outsider, $this->party) . $spare, $this->host));
        self::assertSame($this->publicIds($this->host, $this->member), $this->invited($this->host));
    }

    public function testAnInvitationToAnEndedPartyTellsNobody(): void
    {
        $this->assertJsonResponse($this->authenticatedRequest('DELETE', self::URI . $this->party, $this->host), 200);

        $this->assertNoContent($this->invite($this->host, $this->outsider));

        self::assertSame([], $this->recordedInvitations($this->outsider));
    }

    public function testTheListHoldsEachInvitedUsersPublicIdAndInvitationTimeOldestFirstAndNoInternalId(): void
    {
        $this->assertNoContent($this->invite($this->host, $this->outsider));
        // The last invitation becomes the oldest, so the order follows the invitation time.
        $this->entityManager->getConnection()->executeStatement(
            "UPDATE party_invitations SET created_at = TIMESTAMPTZ '2026-01-01 10:00:00+00' WHERE user_id = :user",
            ['user' => $this->outsider->getId()->toString()],
        );
        $this->entityManager->clear();

        $response = $this->listInvitations($this->host);
        $list = $this->assertJsonResponse($response, 200, 'data')['data'];

        self::assertSame($this->publicIds($this->outsider, $this->host, $this->member), array_column($list, 'userId'));
        foreach ($list as $entry) {
            self::assertSame(['userId', 'displayName', 'invitedAt', 'declinedAt', 'inParty'], array_keys($entry));
            self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/', $entry['invitedAt']);
        }
        self::assertSame([$this->outsider->getName(), $this->host->getName(), $this->member->getName()], array_column($list, 'displayName'));
        self::assertSame([false, true, true], array_column($list, 'inParty'));
        self::assertEquals(new \DateTimeImmutable('2026-01-01T10:00:00+00:00'), new \DateTimeImmutable($list[0]['invitedAt']));
        self::assertGreaterThan(new \DateTimeImmutable('2026-01-01T10:00:00+00:00'), new \DateTimeImmutable($list[1]['invitedAt']));

        $internalIds = [
            $this->host->getId()->toString(),
            $this->member->getId()->toString(),
            $this->outsider->getId()->toString(),
            ...array_column($this->storedInvitations(), 'id'),
            ...array_column($this->storedInvitations(), 'session_id'),
        ];
        self::assertCount(9, $internalIds);
        foreach ($internalIds as $internalId) {
            self::assertStringNotContainsString((string) $internalId, (string) $response->getContent());
        }
    }

    public function testAfterAHostTransferTheNewHostManagesTheInvitationsAndTheFormerHostIsForbidden(): void
    {
        $this->transferHost($this->host, $this->member);

        $this->assertJsonResponse($this->invite($this->host, $this->outsider), 403);
        $this->assertJsonResponse($this->revoke($this->host, $this->member), 403);
        $this->assertJsonResponse($this->listInvitations($this->host), 403);
        self::assertSame($this->publicIds($this->host, $this->member), $this->invited($this->member));

        $this->assertNoContent($this->invite($this->member, $this->outsider));
        self::assertSame($this->publicIds($this->host, $this->member, $this->outsider), $this->invited($this->member));

        $this->assertNoContent($this->revoke($this->member, $this->outsider));
        self::assertSame($this->publicIds($this->host, $this->member), $this->invited($this->member));
        self::assertSame([], $this->left);
    }

    public function testANewHostRevokesThePartysCreatorWhoIsThenAnsweredAsForAPartyThatDoesNotExist(): void
    {
        $this->transferHost($this->host, $this->member);

        $this->assertNoContent($this->revoke($this->member, $this->host));

        self::assertSame($this->publicIds($this->member), $this->invited($this->member));
        self::assertSame($this->publicIds($this->member), $this->members($this->member));
        self::assertSame([$this->host->getId()->toString()], $this->left);
        $this->assertAnsweredAsForAMissingParty($this->host, $this->member->getPublicId());
    }

    public function testTheInvitationRoutesAnswerTheHostOfAnEndedPartyAsTheyDoForAnActiveOne(): void
    {
        $this->assertJsonResponse($this->authenticatedRequest('DELETE', self::URI . $this->party, $this->host), 200);

        $this->assertNoContent($this->invite($this->host, $this->outsider));
        self::assertSame($this->publicIds($this->host, $this->member, $this->outsider), $this->invited($this->host));

        $this->assertNoContent($this->revoke($this->host, $this->outsider));
        $this->assertNoContent($this->revoke($this->host, $this->member));
        self::assertSame($this->publicIds($this->host), $this->invited($this->host));
        self::assertSame($this->publicIds($this->host), $this->members($this->host));
        self::assertSame([$this->member->getId()->toString()], $this->left);
        self::assertSame(['removed'], $this->leaveReasons($this->member), 'The member of the ended party is removed from it.');
    }

    /**
     * The caller gets, byte for byte, the answer an unknown party ID gets: from the three
     * invitation routes and from the party's two reads.
     */
    private function assertAnsweredAsForAMissingParty(User $caller, PublicId $namedUser): void
    {
        $unknown = new PublicId()->toString();
        $hidden = [...$this->routes($this->party, $namedUser), ['GET', self::URI . $this->party], ['GET', self::URI . $this->party . '/members/']];
        $missing = [...$this->routes($unknown, $namedUser), ['GET', self::URI . $unknown], ['GET', self::URI . $unknown . '/members/']];

        foreach ($hidden as $index => [$method, $uri]) {
            $answer = $this->authenticatedRequest($method, $uri, $caller);
            $expected = $this->authenticatedRequest($missing[$index][0], $missing[$index][1], $caller);

            self::assertSame(404, $answer->getStatusCode(), $method . ' ' . $uri);
            self::assertSame(404, $expected->getStatusCode(), $method . ' ' . $missing[$index][1]);
            self::assertSame(self::MISSING, $answer->getContent(), $method . ' ' . $uri);
            self::assertSame($expected->getContent(), $answer->getContent(), $method . ' ' . $uri);
        }
    }

    /** @return list<array{string, string}> the method and URI of each invitation route */
    private function routes(string $party, PublicId $user): array
    {
        $invitations = self::URI . $party . '/invitations/';

        return [
            ['PUT', $invitations . $user->toString()],
            ['DELETE', $invitations . $user->toString()],
            ['GET', $invitations],
        ];
    }

    /**
     * The caller invites the user to the test's party and gets the route's answer back. This takes
     * the place of the shared invite, which asserts that the invite succeeded: the tests here
     * assert on refusals too.
     */
    private function invite(User $caller, User|PublicId $user): Response
    {
        return $this->authenticatedRequest('PUT', $this->invitationUri($user, $this->party), $caller);
    }

    private function decline(User $caller): Response
    {
        return $this->authenticatedRequest('DELETE', self::URI . 'invitations/' . $this->party, $caller);
    }

    /** @return list<string> the parties the user is asked to join, as they read them */
    private function pending(User $user): array
    {
        return array_column($this->assertJsonResponse($this->authenticatedRequest('GET', self::URI . 'invitations', $user), 200, 'data')['data'], 'partyId');
    }

    /** @return array{string, ?string} where the party's link says the user stands, and what they made of their invitation */
    private function standing(User $user): array
    {
        $preview = $this->assertJsonResponse($this->authenticatedRequest('GET', self::URI . $this->party . '/preview', $user), 200, 'data')['data'];

        return [$preview['status'], $preview['invitation']];
    }

    /** @return array<string, mixed> the user's invitation as the party's host reads it */
    private function invitationOf(User $user): array
    {
        $list = $this->assertJsonResponse($this->listInvitations($this->host), 200, 'data')['data'];

        return array_column($list, null, 'userId')[$user->getPublicId()->toString()];
    }

    private function revoke(User $caller, User|PublicId $user): Response
    {
        return $this->authenticatedRequest('DELETE', $this->invitationUri($user, $this->party), $caller);
    }

    private function listInvitations(User $caller, ?string $party = null): Response
    {
        return $this->authenticatedRequest('GET', self::URI . ($party ?? $this->party) . '/invitations/', $caller);
    }

    private function assertNoContent(Response $response): void
    {
        self::assertSame(204, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('', $response->getContent());
    }

    /** @return list<string> the invited users' public IDs as the party's host reads them, oldest invitation first */
    private function invited(User $host, ?string $party = null): array
    {
        return array_column($this->assertJsonResponse($this->listInvitations($host, $party), 200, 'data')['data'], 'userId');
    }

    /** @return list<string> the members' user public IDs as a member reads them */
    private function members(User $reader): array
    {
        $response = $this->authenticatedRequest('GET', self::URI . $this->party . '/members/', $reader);

        return array_column($this->assertJsonResponse($response, 200, 'data')['data'], 'userId');
    }

    /** @return list<string|null> the reasons the user's participations in the test's party ended, null for a live one */
    private function leaveReasons(User $user): array
    {
        return $this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT participant.left_reason FROM party_participants participant'
            . ' JOIN party_sessions session ON session.id = participant.session_id'
            . ' WHERE session.public_id = :party AND participant.user_id = :user',
            ['party' => $this->party, 'user' => $user->getId()->toString()],
        );
    }

    /** @return list<array<string, mixed>> the stored invitations to the party, of one user or of all: each row's IDs and time */
    private function storedInvitations(?User $user = null): array
    {
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT invitation.id, invitation.session_id, invitation.user_id, invitation.created_at FROM party_invitations invitation'
            . ' JOIN party_sessions session ON session.id = invitation.session_id'
            . ' WHERE session.public_id = :party ORDER BY invitation.created_at, invitation.id',
            ['party' => $this->party],
        );

        return $user === null
            ? $rows
            : array_filter($rows, static fn (array $row): bool => $row['user_id'] === $user->getId()->toString()) |> array_values(...);
    }

    /** @return array<string, string> the bars on the test's party, as their source by user ID */
    private function barSources(): array
    {
        /** @var array<string, string> */
        return $this->entityManager->getConnection()->fetchAllKeyValue(
            'SELECT bar.user_id, bar.source FROM party_bars bar'
            . ' JOIN party_sessions session ON session.id = bar.session_id'
            . ' WHERE session.public_id = :party ORDER BY bar.user_id',
            ['party' => $this->party],
        );
    }

    private function partyId(): Uuid
    {
        return Uuid::fromString((string) $this->entityManager->getConnection()->fetchOne(
            'SELECT id FROM party_sessions WHERE public_id = ?',
            [$this->party],
        ));
    }

    /** @return list<array<string, mixed>> the payload of each invitation event recorded for the user, oldest first */
    private function recordedInvitations(User $user): array
    {
        $payloads = $this->entityManager->getConnection()->fetchFirstColumn(
            "SELECT payload FROM domain_event_outbox WHERE event_name = 'party.invited' AND payload->>'user_id' = ? ORDER BY id",
            [$user->getId()->toString()],
        );

        return array_map(static fn (mixed $payload): array => json_decode((string) $payload, true, flags: JSON_THROW_ON_ERROR), $payloads);
    }

    /** @return list<string> */
    private function publicIds(User ...$users): array
    {
        return array_map(static fn (User $user): string => $user->getPublicId()->toString(), array_values($users));
    }

    private function transferHost(User $host, User $target): void
    {
        $response = $this->authenticatedRequest(
            'POST',
            self::URI . $this->party . '/members/transfer-host',
            $host,
            ['newHostUserId' => $target->getPublicId()->toString()],
        );

        $this->assertJsonResponse($response, 200);
    }
}
