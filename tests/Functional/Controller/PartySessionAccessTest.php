<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Auth\Domain\Model\User;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoEntity;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Shared\Application\Http\BaanderHeader;
use App\Shared\Domain\Model\PublicId;
use App\Tests\Functional\Party\PartyFixtures;
use App\Tests\Functional\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\RouterInterface;

/**
 * Only a party's host and members see it, and only a user its host has invited joins it: the
 * public ID alone admits no one. A signed-in user with the link reads its preview, which names
 * the host and the party's kind and tells them where they stand, and a join that is refused says
 * why. Every other route answers a user who is not a member as for a party that does not exist.
 * A user takes part in at most one active party at a time and leaves it before joining or
 * starting another; the members of an ended party stay its members.
 *
 * The party here has its host, one member who was invited and joined, and an outsider who is
 * neither invited nor a member.
 */
final class PartySessionAccessTest extends TestCase
{
    use PartyFixtures;

    private const URI = '/api/party/sessions/';
    /** The not-found answer for an unknown party, by request language. */
    private const array MISSING = [
        'en' => '{"error":{"message":"Resource not found.","code":404}}',
        'da' => '{"error":{"message":"Ressource ikke fundet.","code":404}}',
    ];

    /** What a user can ask of one party: every party route but the join. */
    private const array REQUESTS_THAT_NAME_A_PARTY = [
        'reading the party',
        'listing the members',
        'setting playback preferences',
        'leaving',
        'steering playback',
        'stepping out',
        'returning',
        'reporting playback',
        'ending the party',
        'handing the host role to the host',
        'handing the host role to an unknown user',
        'inviting themself',
        'revoking the host',
        'listing the invitations',
        'listing the requests to join',
        'admitting themself',
        'declining themself',
        'removing the host',
    ];

    private LibraryEntity $library;
    private VideoEntity $video;
    private User $host;
    private User $member;
    private User $outsider;
    private string $party;

    protected function setUp(): void
    {
        parent::setUp();

        $this->library = $this->library();
        $this->video = $this->video($this->library);
        $this->host = $this->viewer($this->library);
        $this->member = $this->viewer($this->library);
        $this->outsider = $this->viewer($this->library);
        $this->party = $this->createParty($this->host, $this->video);
        $this->invite($this->host, $this->member, $this->party);
        $this->join($this->member, $this->party);
    }

    public function testAnUnauthenticatedCallerIsUnauthorized(): void
    {
        $this->assertJsonResponse($this->anonymousRequest('GET', self::URI), 401);
        $this->assertJsonResponse($this->anonymousRequest('POST', self::URI . $this->party . '/join'), 401);
        $this->assertJsonResponse($this->anonymousRequest('GET', self::URI . $this->party . '/preview'), 401);
        $this->assertJsonResponse($this->anonymousRequest('GET', self::URI . 'invitations'), 401);
        foreach ($this->requestsThatNameAParty($this->outsider) as $request => [$method, $path, $body]) {
            $response = $this->anonymousRequest($method, self::URI . $this->party . $path, $body);

            self::assertSame(401, $response->getStatusCode(), $request . ': ' . $response->getContent());
        }
    }

    public function testAnOutsiderSeesNeitherTheSessionNorItsMembers(): void
    {
        $unknown = new PublicId()->toString();

        $session = $this->assertJsonResponse($this->authenticatedRequest('GET', self::URI . $this->party, $this->outsider), 404);
        $members = $this->assertJsonResponse($this->authenticatedRequest('GET', $this->membersUri($this->party), $this->outsider), 404);

        // The answer does not reveal that the party exists.
        self::assertSame($this->assertJsonResponse($this->authenticatedRequest('GET', self::URI . $unknown, $this->outsider), 404), $session);
        self::assertSame($this->assertJsonResponse($this->authenticatedRequest('GET', $this->membersUri($unknown), $this->outsider), 404), $members);
    }

    public function testTheHostAndAMemberReadTheSessionAndItsMembers(): void
    {
        $expected = [$this->host->getPublicId()->toString(), $this->member->getPublicId()->toString()];
        sort($expected);

        foreach ([$this->host, $this->member] as $user) {
            $session = $this->assertJsonResponse($this->authenticatedRequest('GET', self::URI . $this->party, $user), 200, 'data')['data'];
            $members = $this->assertJsonResponse($this->authenticatedRequest('GET', $this->membersUri($this->party), $user), 200, 'data')['data'];

            self::assertSame($this->party, $session['publicId']);
            $sessionMemberIds = $this->sorted(array_column($session['members'], 'userId'));
            self::assertSame($expected, $sessionMemberIds);
            $listedMemberIds = $this->sorted(array_column($members, 'userId'));
            self::assertSame($expected, $listedMemberIds);
        }
    }

    public function testEachMemberIsShownByDisplayNameAndOnlyTheMemberSeesTheDeviceThatPlaysThePartyForThem(): void
    {
        $host = $this->createTestUser(name: 'Signe Holm');
        self::getContainer()->get(LibraryAccessPortInterface::class)->grant($host->getId(), $this->library->getId());
        $guest = $this->createTestUser(name: 'Åse Lindqvist');
        $party = $this->createParty($host, $this->video);
        $this->invite($host, $guest, $party);
        $hostId = $host->getPublicId()->toString();
        $guestId = $guest->getPublicId()->toString();

        $joined = $this->assertJsonResponse($this->authenticatedRequest('POST', self::URI . $party . '/join', $guest, ['deviceId' => 'guest-phone']), 200, 'data')['data'];
        self::assertSame('Åse Lindqvist', $joined['displayName']);
        self::assertSame('guest-phone', $joined['followDevice'], 'The joiner sees the device their join named.');
        $this->assertJsonResponse($this->authenticatedRequest('POST', self::URI . $party . '/join', $host, ['deviceId' => 'host-tv']), 200);

        $names = self::byUser([$hostId => 'Signe Holm', $guestId => 'Åse Lindqvist']);
        $readers = [
            'the host' => [$host, self::byUser([$hostId => 'host-tv', $guestId => null]), 'guest-phone'],
            'the guest' => [$guest, self::byUser([$hostId => null, $guestId => 'guest-phone']), 'host-tv'],
        ];
        foreach ($readers as $reader => [$user, $devices, $hidden]) {
            $session = $this->authenticatedRequest('GET', self::URI . $party, $user);
            $list = $this->authenticatedRequest('GET', $this->membersUri($party), $user);
            $views = [
                'the party' => $this->assertJsonResponse($session, 200, 'data')['data']['members'],
                'the member list' => $this->assertJsonResponse($list, 200, 'data')['data'],
            ];
            foreach ($views as $view => $members) {
                self::assertSame($names, array_column($members, 'displayName', 'userId') |> self::byUser(...), $reader . ' reading ' . $view);
                self::assertSame($devices, array_column($members, 'followDevice', 'userId') |> self::byUser(...), $reader . ' reading ' . $view);
            }
            self::assertStringNotContainsString($hidden, (string) $session->getContent(), $reader . ' sees another member\'s device in the party.');
            self::assertStringNotContainsString($hidden, (string) $list->getContent(), $reader . ' sees another member\'s device in the member list.');
        }
    }

    public function testTheSessionListHoldsOnlyTheCallersHostedAndJoinedParties(): void
    {
        $other = $this->viewer($this->library);
        $otherParty = $this->createParty($other, $this->video);

        self::assertSame([$this->party], $this->listedParties($this->member));
        self::assertSame([$this->party], $this->listedParties($this->host));
        self::assertSame([$otherParty], $this->listedParties($other));
        self::assertSame([], $this->listedParties($this->outsider));
    }

    public function testAMemberWhoLeftAndHostsAnotherPartyListsOnlyThatParty(): void
    {
        $this->assertJsonResponse($this->authenticatedRequest('POST', self::URI . $this->party . '/leave', $this->member), 200);

        $memberParty = $this->createParty($this->member, $this->video);

        self::assertSame([$memberParty], $this->listedParties($this->member));
        self::assertSame([$this->party], $this->listedParties($this->host));
    }

    /** @return iterable<string, array{string, string}> the state of the party the uninvited user names, and the refusal's code */
    public static function partyStates(): iterable
    {
        yield 'an active party' => ['active', 'party_not_invited'];
        yield 'an ended party' => ['ended', 'party_ended'];
        yield 'a full party' => ['full', 'party_not_invited'];
    }

    #[DataProvider('partyStates')]
    public function testAnUninvitedUsersJoinIsRefusedWithTheReasonAndChangesNothing(string $state, string $code): void
    {
        $party = $this->partyIn($state);
        $members = $this->members($party);

        $this->assertJoinRefused($this->outsider, $party, $code);

        self::assertSame($members, $this->members($party));
        self::assertSame([], $this->listedParties($this->outsider));
    }

    public function testAJoinToAPartyThatDoesNotExistIsNotFound(): void
    {
        foreach ([null, 'da'] as $language) {
            $missing = $this->requestIn('POST', self::URI . new PublicId()->toString() . '/join', $this->outsider, $language);

            self::assertSame(404, $missing->getStatusCode());
            self::assertSame(self::MISSING[$language ?? 'en'], $missing->getContent());
        }
    }

    public function testAnUninvitedUsersPreviewNamesTheHostAndTheKindAndOffersToAsk(): void
    {
        $response = $this->authenticatedRequest('GET', self::URI . $this->party . '/preview', $this->outsider);
        $preview = $this->assertJsonResponse($response, 200, 'data')['data'];

        self::assertSame([
            'publicId' => $this->party,
            'kind' => 'watch_party',
            'hostDisplayName' => $this->host->getName(),
            'status' => 'can_ask',
            'barSource' => null,
            'invitation' => null,
            'recap' => false,
            'endedByAdministrator' => false,
            'requestExpiresAt' => null,
        ], $preview);
        // Nothing else of the party: neither who takes part nor what it plays.
        foreach ([$this->host->getPublicId(), $this->member->getPublicId(), $this->video->getPublicId()] as $publicId) {
            self::assertStringNotContainsString($publicId->toString(), (string) $response->getContent());
        }
    }

    public function testThePreviewTellsEachViewerWhereTheyStand(): void
    {
        self::assertSame('member', $this->preview($this->host)['status']);
        self::assertSame('member', $this->preview($this->member)['status']);

        $this->invite($this->host, $this->outsider, $this->party);
        self::assertSame('invited', $this->preview($this->outsider)['status']);

        // A member who left keeps their invitation.
        $left = $this->viewer($this->library);
        $this->invite($this->host, $left, $this->party);
        $this->join($left, $this->party);
        $this->assertJsonResponse($this->authenticatedRequest('POST', self::URI . $this->party . '/leave', $left), 200);
        self::assertSame('invited', $this->preview($left)['status']);

        $this->assertNoContent($this->authenticatedRequest('DELETE', $this->invitationUri($this->member, $this->party), $this->host));
        $this->assertNoContent($this->authenticatedRequest('DELETE', $this->invitationUri($this->outsider, $this->party), $this->host));
        // Only a live member's removal bars: a withdrawn invitation leaves the user free to ask.
        $removed = $this->preview($this->member);
        self::assertSame(['barred', 'removed_by_host'], [$removed['status'], $removed['barSource']]);
        self::assertSame('can_ask', $this->preview($this->outsider)['status']);
    }

    public function testAnEndedPartysPreviewOffersItsRecapToItsMembersAlone(): void
    {
        $this->partyIn('ended');

        foreach ([[$this->host, true], [$this->member, true], [$this->outsider, false]] as [$user, $recap]) {
            $preview = $this->preview($user);
            self::assertSame(['ended', $recap, false], [$preview['status'], $preview['recap'], $preview['endedByAdministrator']]);
        }
    }

    public function testThePreviewShowsAPartyWhoseEndFellDueAsEndedAndLeavesStoringTheEndToATurn(): void
    {
        // No player has reported for eleven minutes, so the party was abandoned a minute ago.
        $this->entityManager->getConnection()->executeStatement(
            "UPDATE party_participants SET lease_expires_at = clock_timestamp() - interval '11 minutes'"
            . ' WHERE session_id = (SELECT id FROM party_sessions WHERE public_id = ?)',
            [$this->party],
        );
        $stored = $this->partyRow();

        $preview = $this->preview($this->member);
        self::assertSame(['ended', true], [$preview['status'], $preview['recap']]);
        self::assertSame('ended', $this->preview($this->outsider)['status']);
        self::assertSame($stored, $this->partyRow(), 'The preview stores nothing: no end, no revision and no participation\'s end.');

        $this->assertJsonResponse($this->authenticatedRequest('GET', self::URI . $this->party, $this->host), 200);
        $settled = $this->partyRow();
        self::assertNotNull($settled['ended_at'], 'The host\'s read takes a turn, which stores the end.');
        self::assertGreaterThan($stored['revision'], $settled['revision']);
    }

    public function testThePreviewOfAPartyThatDoesNotExistIsNotFound(): void
    {
        $missing = $this->authenticatedRequest('GET', self::URI . new PublicId()->toString() . '/preview', $this->outsider);

        self::assertSame(404, $missing->getStatusCode());
        self::assertSame(self::MISSING['en'], $missing->getContent());
    }

    public function testAJoinFromASecondDeviceMovesTheFollowingRoleToIt(): void
    {
        foreach (['phone', 'tv'] as $device) {
            $response = $this->authenticatedRequest('POST', self::URI . $this->party . '/join', $this->member, ['deviceId' => $device]);
            self::assertSame('member', $this->assertJsonResponse($response, 200, 'data')['data']['role']);

            self::assertSame($device, $this->followDevice($this->party, $this->member));
        }
    }

    public function testAJoinOrCreationWhileLiveInAnotherPartyAsksTheUserToLeaveItFirst(): void
    {
        $other = $this->viewer($this->library);
        $otherParty = $this->createParty($other, $this->video);
        $this->invite($other, $this->member, $otherParty);

        $this->assertJoinRefused($this->member, $otherParty, 'party_in_another_party');
        $created = $this->assertJsonResponse($this->authenticatedRequest('POST', self::URI, $this->member, [
            'kind' => 'watch_party',
            'item' => ['type' => 'video', 'id' => $this->video->getPublicId()->toString()],
        ]), 409, 'error')['error'];
        self::assertSame(['reason' => 'party_in_another_party'], $created['details']);
        self::assertSame([$this->party], $this->listedParties($this->member));

        $this->assertJsonResponse($this->authenticatedRequest('POST', self::URI . $this->party . '/leave', $this->member), 200);

        self::assertSame('member', $this->join($this->member, $otherParty)['role']);
        self::assertSame([$otherParty], $this->listedParties($this->member));
    }

    public function testTheCallersPendingInvitationsListLivePartiesTheyHaveNotJoinedNewestFirst(): void
    {
        $first = $this->viewer($this->library);
        $second = $this->viewer($this->library);
        $ended = $this->viewer($this->library);
        $withdrawn = $this->viewer($this->library);
        $parties = [];
        foreach ([$first, $second, $ended, $withdrawn] as $host) {
            $parties[] = $party = $this->createParty($host, $this->video);
            $this->invite($host, $this->outsider, $party);
        }
        $this->invite($this->host, $this->outsider, $this->party);
        $this->assertJsonResponse($this->authenticatedRequest('DELETE', self::URI . $parties[2], $ended), 200);
        $this->assertNoContent($this->authenticatedRequest('DELETE', $this->invitationUri($this->outsider, $parties[3]), $withdrawn));
        $this->entityManager->getConnection()->executeStatement(
            "UPDATE party_invitations SET created_at = created_at - interval '1 hour' WHERE session_id = (SELECT id FROM party_sessions WHERE public_id = ?)",
            [$parties[0]],
        );
        $this->join($this->outsider, $this->party);

        $response = $this->authenticatedRequest('GET', self::URI . 'invitations', $this->outsider);
        $invitations = $this->assertJsonResponse($response, 200, 'data')['data'];

        self::assertSame([$parties[1], $parties[0]], array_column($invitations, 'partyId'));
        self::assertSame(['partyId', 'kind', 'hostDisplayName', 'invitedAt'], array_keys($invitations[0]));
        self::assertSame(['watch_party', $second->getName()], [$invitations[0]['kind'], $invitations[0]['hostDisplayName']]);
        self::assertSame([], $this->assertJsonResponse($this->authenticatedRequest('GET', self::URI . 'invitations', $this->member), 200, 'data')['data']);
    }

    public function testAnInvitedUserJoinsAndThenReadsThePartyAndItsMembersAndFindsItInTheirSessionList(): void
    {
        $this->invite($this->host, $this->outsider, $this->party);
        // The invitation alone shows nothing of the party: only joining it does.
        $this->assertJsonResponse($this->authenticatedRequest('GET', self::URI . $this->party, $this->outsider), 404);
        self::assertSame([], $this->listedParties($this->outsider));

        $joined = $this->join($this->outsider, $this->party);

        self::assertSame($this->outsider->getPublicId()->toString(), $joined['userId']);
        self::assertSame($this->party, $joined['sessionId']);
        self::assertSame('member', $joined['role']);
        $session = $this->assertJsonResponse($this->authenticatedRequest('GET', self::URI . $this->party, $this->outsider), 200, 'data')['data'];
        self::assertSame($this->party, $session['publicId']);
        self::assertSame($this->publicIds($this->host, $this->member, $this->outsider), $this->sorted(array_column($session['members'], 'userId')));
        self::assertSame($this->publicIds($this->host, $this->member, $this->outsider), $this->members($this->party, $this->outsider));
        self::assertSame([$this->party], $this->listedParties($this->outsider));
    }

    public function testAMemberWhoLeftJoinsAgainOnTheSameInvitationAndResumesTheirParticipation(): void
    {
        $participation = $this->memberRows($this->party)[$this->member->getPublicId()->toString()];
        $this->assertJsonResponse($this->authenticatedRequest('POST', self::URI . $this->party . '/leave', $this->member), 200);
        $this->assertJsonResponse($this->authenticatedRequest('GET', self::URI . $this->party, $this->member), 404);

        $joined = $this->join($this->member, $this->party);

        self::assertSame('member', $joined['role']);
        self::assertSame($participation, $joined['publicId'], 'The join resumes the participation the member left.');
        self::assertSame($this->publicIds($this->host, $this->member), $this->members($this->party, $this->member));
        self::assertSame([$this->party], $this->listedParties($this->member));
    }

    public function testThePartysCreatorHandsTheHostRoleOverLeavesAndJoinsAgainAsAMember(): void
    {
        $this->assertJsonResponse($this->authenticatedRequest(
            'POST',
            self::URI . $this->party . '/members/transfer-host',
            $this->host,
            ['newHostUserId' => $this->member->getPublicId()->toString()],
        ), 200);
        $this->assertJsonResponse($this->authenticatedRequest('POST', self::URI . $this->party . '/leave', $this->host), 200);
        $this->assertJsonResponse($this->authenticatedRequest('GET', self::URI . $this->party, $this->host), 404);

        $joined = $this->join($this->host, $this->party);

        self::assertSame('member', $joined['role']);
        $session = $this->assertJsonResponse($this->authenticatedRequest('GET', self::URI . $this->party, $this->host), 200, 'data')['data'];
        self::assertSame($this->member->getPublicId()->toString(), $session['hostUserId']);
        self::assertEquals(
            [$this->host->getPublicId()->toString() => 'member', $this->member->getPublicId()->toString() => 'host'],
            array_column($session['members'], 'role', 'userId'),
        );
    }

    public function testAFullPartyTakesAMemberBackAndRefusesAnInvitedUser(): void
    {
        $party = $this->partyIn('full');
        $this->invite($this->host, $this->outsider, $party);
        $rows = $this->memberRows($party);

        // A returning member already holds a place: the host and the member come back to their own participations.
        foreach ([[$this->host, 'host'], [$this->member, 'member']] as [$user, $role]) {
            $joined = $this->join($user, $party);
            self::assertSame($rows[$user->getPublicId()->toString()], $joined['publicId']);
            self::assertSame($role, $joined['role']);
        }

        $refused = $this->assertJsonResponse($this->authenticatedRequest('POST', self::URI . $party . '/join', $this->outsider), 409, 'error')['error'];
        self::assertSame('The party is full. Try again when someone leaves.', $refused['message']);
        self::assertSame(['reason' => 'party_full'], $refused['details']);
        self::assertSame($this->publicIds($this->host, $this->member), $this->members($party));
        self::assertSame([], $this->listedParties($this->outsider));
    }

    public function testAnEndedPartyRefusesItsHostItsMembersAndAnInvitedUser(): void
    {
        $this->invite($this->host, $this->outsider, $this->party);
        $party = $this->partyIn('ended');

        foreach ([$this->host, $this->member, $this->outsider] as $user) {
            $refused = $this->assertJsonResponse($this->authenticatedRequest('POST', self::URI . $party . '/join', $user), 409, 'error')['error'];
            self::assertSame('The party has ended. Ask its host to start a new one.', $refused['message']);
            self::assertSame(['reason' => 'party_ended'], $refused['details']);
        }

        self::assertSame($this->publicIds($this->host, $this->member), $this->members($party));
    }

    public function testTheMembersOfAnEndedPartyHostAndJoinAnotherParty(): void
    {
        $ended = $this->partyIn('ended');

        // Ending the party closes its members' participations, so neither is held by it.
        $next = $this->createParty($this->member, $this->video);
        $this->invite($this->member, $this->host, $next);
        $joined = $this->join($this->host, $next);

        self::assertSame('member', $joined['role']);
        self::assertSame([$next], $this->listedParties($this->member));
        self::assertSame([$next], $this->listedParties($this->host));
        // They are still members of the ended party and still read it.
        self::assertSame($this->publicIds($this->host, $this->member), $this->members($ended, $this->member));
    }

    public function testARevokedMembersJoinIsRefusedAsARemovalAndARevokedInviteeMayStillAsk(): void
    {
        // One revoked user had joined, the other was only invited.
        $this->invite($this->host, $this->outsider, $this->party);
        foreach ([$this->member, $this->outsider] as $user) {
            $this->assertNoContent($this->authenticatedRequest('DELETE', $this->invitationUri($user, $this->party), $this->host));
        }

        $this->assertJoinRefused($this->member, $this->party, 'party_removed_by_host');
        $this->assertJoinRefused($this->outsider, $this->party, 'party_not_invited');

        self::assertSame($this->publicIds($this->host), $this->members($this->party));
        $asked = $this->assertJsonResponse($this->authenticatedRequest('POST', self::URI . $this->party . '/requests/', $this->outsider), 200, 'data')['data'];
        self::assertSame('requested', $asked['status']);
    }

    public function testAMemberWhoLeftNoLongerSeesTheParty(): void
    {
        $this->assertJsonResponse($this->authenticatedRequest('POST', self::URI . $this->party . '/leave', $this->member), 200);

        $this->assertJsonResponse($this->authenticatedRequest('GET', self::URI . $this->party, $this->member), 404);
        $this->assertJsonResponse($this->authenticatedRequest('GET', $this->membersUri($this->party), $this->member), 404);
        self::assertSame([], $this->listedParties($this->member));
    }

    public function testAnEndedPartyLeavesTheSessionListOfItsHostAndMembers(): void
    {
        $this->assertJsonResponse($this->authenticatedRequest('DELETE', self::URI . $this->party, $this->host), 200);

        // Ending a party keeps its members, so only the active filter drops it from the lists.
        self::assertSame([], $this->listedParties($this->host));
        self::assertSame([], $this->listedParties($this->member));
    }

    /** @return iterable<string, array{string, string}> how the caller comes not to be a member of the party, and what they ask of it */
    public static function requestsOfAUserWhoIsNotAMember(): iterable
    {
        $callers = [
            'never invited' => 'a user who was never invited',
            // An invitation alone shows nothing of the party: only joining it does.
            'invited' => 'an invited user who has not joined',
            'revoked' => 'a member the host revoked',
        ];

        foreach ($callers as $caller => $described) {
            foreach (self::REQUESTS_THAT_NAME_A_PARTY as $request) {
                yield $described . ', ' . $request => [$caller, $request];
            }
        }
    }

    #[DataProvider('requestsOfAUserWhoIsNotAMember')]
    public function testEveryRouteButTheJoinAnswersAUserWhoIsNotAMemberAsForAPartyThatDoesNotExistAndChangesNothing(string $caller, string $request): void
    {
        $user = $this->userWhoIsNotAMember($caller);
        [$method, $path, $body] = $this->requestsThatNameAParty($user)[$request];
        $this->assertARefusalReadsDifferentlyInDanish($user);
        $stored = $this->storedParty();

        $this->assertAnsweredAsForAMissingParty($user, $this->party, $method, $path, $body);

        self::assertSame($stored, $this->storedParty());
    }

    public function testTheHostAndAMemberSetTheirOwnPlaybackPreferences(): void
    {
        $preferences = [
            [$this->host, ['audioProfileId' => 'surround', 'subtitleTrackId' => 'dan']],
            [$this->member, ['audioProfileId' => 'stereo', 'subtitleTrackId' => 'eng']],
        ];

        foreach ($preferences as [$user, $chosen]) {
            $updated = $this->assertJsonResponse($this->authenticatedRequest('PATCH', self::URI . $this->party . '/members/me', $user, $chosen), 200, 'data')['data'];

            self::assertSame($user->getPublicId()->toString(), $updated['userId']);
            self::assertSame($chosen, ['audioProfileId' => $updated['audioProfileId'], 'subtitleTrackId' => $updated['subtitleTrackId']]);
        }

        $members = array_column($this->session($this->host)['members'], null, 'userId');
        foreach ($preferences as [$user, $chosen]) {
            $member = $members[$user->getPublicId()->toString()];
            self::assertSame($chosen, ['audioProfileId' => $member['audioProfileId'], 'subtitleTrackId' => $member['subtitleTrackId']]);
        }
    }

    public function testAnEndedPartyIsStillReadAndLeftByItsMembers(): void
    {
        $party = $this->partyIn('ended');

        foreach ([$this->host, $this->member] as $user) {
            $session = $this->session($user);
            self::assertFalse($session['isActive']);
            self::assertSame($this->publicIds($this->host, $this->member), $this->sorted(array_column($session['members'], 'userId')));
            self::assertSame($this->publicIds($this->host, $this->member), $this->members($party, $user));
        }
        // Ending the party ended the participations with that reason and kept them.
        self::assertSame(
            [$this->host->getId()->toString() => 'party_ended', $this->member->getId()->toString() => 'party_ended'],
            $this->leaveReasons($party, $this->host, $this->member),
        );

        $this->assertJsonResponse($this->authenticatedRequest('POST', self::URI . $party . '/leave', $this->member), 200);

        $this->assertJsonResponse($this->authenticatedRequest('GET', self::URI . $party, $this->member), 404);
        self::assertSame($this->publicIds($this->host), $this->members($party));
        self::assertFalse($this->session($this->host)['isActive']);
        self::assertSame(
            [$this->host->getId()->toString() => 'party_ended', $this->member->getId()->toString() => 'left'],
            $this->leaveReasons($party, $this->host, $this->member),
        );
    }

    public function testNoRouteOutsideTheApiServesThePartySession(): void
    {
        $router = self::getContainer()->get(RouterInterface::class);
        self::assertInstanceOf(RouterInterface::class, $router);
        foreach ($router->getRouteCollection() as $name => $route) {
            self::assertStringStartsNotWith('/ws/party', $route->getPath(), $name);
        }

        $content = (string) $this->anonymousRequest('GET', '/ws/party/' . $this->party . '/')->getContent();

        $decoded = json_decode($content, true);
        self::assertFalse(is_array($decoded) && (array_key_exists('session', $decoded) || array_key_exists('data', $decoded)), $content);
        self::assertStringNotContainsString($this->host->getPublicId()->toString(), $content);
        self::assertStringNotContainsString($this->video->getPublicId()->toString(), $content);
    }

    /**
     * The party in the named state, with its host and the member in it: the test's party as it
     * is or ended, or a party of two places, which the two fill.
     */
    private function partyIn(string $state): string
    {
        if ($state === 'full') {
            // A user takes part in one active party at a time, so the test's party ends first.
            $this->assertJsonResponse($this->authenticatedRequest('DELETE', self::URI . $this->party, $this->host), 200);
            $party = $this->createParty($this->host, $this->video, maxMembers: 2);
            $this->invite($this->host, $this->member, $party);
            $this->join($this->member, $party);

            return $party;
        }
        if ($state === 'ended') {
            $this->assertJsonResponse($this->authenticatedRequest('DELETE', self::URI . $this->party, $this->host), 200);
        }

        return $this->party;
    }

    /** The user's join is refused with the code, and the user takes no part in the party. */
    private function assertJoinRefused(User $user, string $party, string $code): void
    {
        $refused = $this->assertJsonResponse($this->authenticatedRequest('POST', self::URI . $party . '/join', $user), 409, 'error')['error'];

        self::assertSame(['reason' => $code], $refused['details']);
    }

    /** @return array<string, mixed> the test's party's link preview, as the user reads it */
    private function preview(User $user): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('GET', self::URI . $this->party . '/preview', $user), 200, 'data')['data'];
    }

    /** @return array{ended_at: mixed, revision: int, updated_at: string, left_at: list<mixed>} the test's party's row and when each participation in it ended */
    private function partyRow(): array
    {
        $connection = $this->entityManager->getConnection();
        $party = $connection->fetchAssociative('SELECT id, ended_at, revision, updated_at FROM party_sessions WHERE public_id = ?', [$this->party]);
        self::assertIsArray($party);

        return [
            'ended_at' => $party['ended_at'],
            'revision' => (int) $party['revision'],
            'updated_at' => (string) $party['updated_at'],
            'left_at' => $connection->fetchFirstColumn('SELECT left_at FROM party_participants WHERE session_id = ? ORDER BY user_id', [$party['id']]),
        ];
    }

    private function followDevice(string $party, User $user): ?string
    {
        $device = $this->entityManager->getConnection()->fetchOne(
            'SELECT participant.follow_device FROM party_participants participant'
            . ' JOIN party_sessions party ON party.id = participant.session_id'
            . ' WHERE party.public_id = :party AND participant.user_id = :user',
            ['party' => $party, 'user' => $user->getId()->toString()],
        );

        return $device === false ? null : $device;
    }

    private function assertNoContent(Response $response): void
    {
        self::assertSame(204, $response->getStatusCode(), (string) $response->getContent());
    }

    /**
     * The user's request to the party gets the status, body and headers the same request to an
     * unknown party ID gets, in the default language and in Danish.
     *
     * @param array<string, mixed> $body
     */
    private function assertAnsweredAsForAMissingParty(User $user, string $party, string $method, string $path, array $body = []): void
    {
        $unknown = new PublicId()->toString();

        foreach ([null, 'da'] as $language) {
            $route = $method . ' ' . $path . ' in ' . ($language ?? 'the default language');
            $hidden = $this->requestIn($method, self::URI . $party . $path, $user, $language, $body);
            $missing = $this->requestIn($method, self::URI . $unknown . $path, $user, $language, $body);

            self::assertSame(404, $hidden->getStatusCode(), $route . ': ' . $hidden->getContent());
            self::assertSame(404, $missing->getStatusCode(), $route . ': ' . $missing->getContent());
            self::assertSame(self::MISSING[$language ?? 'en'], $missing->getContent(), $route);
            self::assertSame($missing->getContent(), $hidden->getContent(), $route);
            self::assertSame($this->headersOf($missing), $this->headersOf($hidden), $route);
        }
    }

    /** A translated refusal reads differently in Danish, so a comparison made in Danish is not idle. */
    private function assertARefusalReadsDifferentlyInDanish(User $user): void
    {
        self::assertSame('{"error":{"message":"Forbudt.","code":403}}', $this->requestIn('GET', '/api/admin/users', $user, 'da')->getContent());
    }

    /**
     * Each request to a party route as the user would send it: the method, the path after the
     * party's public ID, and the body.
     *
     * @return array<string, array{string, string, array<string, mixed>}>
     */
    private function requestsThatNameAParty(User $caller): array
    {
        return [
            'reading the party' => ['GET', '', []],
            'listing the members' => ['GET', '/members/', []],
            'setting playback preferences' => ['PATCH', '/members/me', ['audioProfileId' => 'stereo', 'subtitleTrackId' => 'eng']],
            'leaving' => ['POST', '/leave', []],
            'steering playback' => ['POST', '/commands', ['requestId' => '0193b3c4-1d2e-7f00-8a00-000000000001', 'action' => 'pause']],
            'stepping out' => ['POST', '/step-out', ['requestId' => '0193b3c4-1d2e-7f00-8a00-000000000002']],
            'returning' => ['POST', '/return', ['requestId' => '0193b3c4-1d2e-7f00-8a00-000000000003']],
            'reporting playback' => ['POST', '/reports', ['deviceId' => 'phone', 'health' => 'in_sync']],
            'ending the party' => ['DELETE', '', []],
            'handing the host role to the host' => ['POST', '/members/transfer-host', ['newHostUserId' => $this->host->getPublicId()->toString()]],
            // Whether a user has the public ID is for the host alone to learn.
            'handing the host role to an unknown user' => ['POST', '/members/transfer-host', ['newHostUserId' => new PublicId()->toString()]],
            'inviting themself' => ['PUT', '/invitations/' . $caller->getPublicId()->toString(), []],
            'revoking the host' => ['DELETE', '/invitations/' . $this->host->getPublicId()->toString(), []],
            'listing the invitations' => ['GET', '/invitations/', []],
            'listing the requests to join' => ['GET', '/requests/', []],
            'admitting themself' => ['POST', '/requests/' . $caller->getPublicId()->toString() . '/admit', []],
            'declining themself' => ['POST', '/requests/' . $caller->getPublicId()->toString() . '/decline', []],
            'removing the host' => ['DELETE', '/members/' . $this->host->getPublicId()->toString(), []],
        ];
    }

    /** The user who is not a member of the party, for the named reason. */
    private function userWhoIsNotAMember(string $reason): User
    {
        if ($reason === 'invited') {
            $this->invite($this->host, $this->outsider, $this->party);
        }
        if ($reason === 'revoked') {
            $revoked = $this->authenticatedRequest('DELETE', $this->invitationUri($this->member, $this->party), $this->host);
            self::assertSame(204, $revoked->getStatusCode(), (string) $revoked->getContent());

            return $this->member;
        }

        return $this->outsider;
    }

    /**
     * The party as its host reads it, with its members and its invitations.
     *
     * @return array<string, mixed>
     */
    private function storedParty(): array
    {
        $invitations = $this->authenticatedRequest('GET', self::URI . $this->party . '/invitations/', $this->host);
        // The instant of the read is no part of what is stored.
        $party = $this->session($this->host);
        unset($party['serverTime']);

        return [
            'party' => $party,
            'invitations' => $this->assertJsonResponse($invitations, 200, 'data')['data'],
        ];
    }

    /** @return array<string, mixed> the test's party, with its members, as one of them reads it */
    private function session(User $member): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('GET', self::URI . $this->party, $member), 200, 'data')['data'];
    }

    /** @param array<string, mixed> $body */
    private function requestIn(string $method, string $uri, User $user, ?string $acceptLanguage, array $body = []): Response
    {
        $server = ['CONTENT_TYPE' => 'application/json', BaanderHeader::TestUserId->serverKey() => $user->getId()->toString()];
        if ($acceptLanguage !== null) {
            $server['HTTP_ACCEPT_LANGUAGE'] = $acceptLanguage;
        }
        $this->client->request($method, $uri, server: $server, content: $body === [] ? null : json_encode($body, JSON_THROW_ON_ERROR));

        return $this->client->getResponse();
    }

    /** @return array<string, list<string|null>> the response's headers, without the time it was sent */
    private function headersOf(Response $response): array
    {
        $headers = $response->headers->all();
        unset($headers['date']);
        ksort($headers);

        return $headers;
    }

    /**
     * @param array<string, ?string> $values
     *
     * @return array<string, ?string> the values ordered by the user public ID they are keyed by
     */
    private static function byUser(array $values): array
    {
        ksort($values);

        return $values;
    }

    /** @return list<string> the members' user public IDs, sorted, as a member reads them: the host unless another is named */
    private function members(string $party, ?User $reader = null): array
    {
        return $this->sorted(array_keys($this->memberRows($party, $reader)));
    }

    /** @return array<string, string> each member's participation public ID by their user's public ID, as a member reads them */
    private function memberRows(string $party, ?User $reader = null): array
    {
        $response = $this->authenticatedRequest('GET', $this->membersUri($party), $reader ?? $this->host);

        return array_column($this->assertJsonResponse($response, 200, 'data')['data'], 'publicId', 'userId');
    }

    /** @return list<string> the users' public IDs, sorted */
    private function publicIds(User ...$users): array
    {
        return array_map(static fn (User $user): string => $user->getPublicId()->toString(), array_values($users)) |> $this->sorted(...);
    }

    /** @return array<string, string|null> the reason each user's participation in the party ended, by user ID in the given order; null for a live one */
    private function leaveReasons(string $party, User ...$users): array
    {
        $reasons = [];
        foreach ($users as $user) {
            $reasons[$user->getId()->toString()] = $this->entityManager->getConnection()->fetchOne(
                'SELECT participant.left_reason FROM party_participants participant'
                . ' JOIN party_sessions party ON party.id = participant.session_id'
                . ' WHERE party.public_id = :party AND participant.user_id = :user',
                ['party' => $party, 'user' => $user->getId()->toString()],
            );
        }

        return $reasons;
    }

    /** @return list<string> */
    private function listedParties(User $user): array
    {
        $data = $this->assertJsonResponse($this->authenticatedRequest('GET', self::URI, $user), 200, 'data')['data'];

        return $this->sorted(array_column($data, 'publicId'));
    }

    private function membersUri(string $party): string
    {
        return self::URI . $party . '/members/';
    }

    /**
     * @param list<string> $values
     *
     * @return list<string>
     */
    private function sorted(array $values): array
    {
        sort($values);

        return $values;
    }
}
