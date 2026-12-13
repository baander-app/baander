<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Auth\Domain\Model\User;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoEntity;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Shared\Domain\Model\PublicId;
use App\Tests\Functional\Party\PartyFixtures;
use App\Tests\Functional\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ending a party, handing on its host role and removing its members belong to its host. A member
 * who is not the host is forbidden all three, and the host hands the role only to another member
 * of the party who may host. When the host leaves, the earliest-joined member who may host takes
 * the role; with none, the party runs out.
 */
final class PartyHostActionsTest extends TestCase
{
    use PartyFixtures;

    private const URI = '/api/party/sessions/';

    private LibraryEntity $library;
    private VideoEntity $video;
    private User $host;
    private User $member;
    private string $party;

    protected function setUp(): void
    {
        parent::setUp();

        $this->library = $this->library();
        $this->video = $this->video($this->library);
        $this->host = $this->viewer($this->library);
        $this->member = $this->viewer($this->library);
        $this->party = $this->createParty($this->host, $this->video);
        $this->invite($this->host, $this->member, $this->party);
        $this->join($this->member, $this->party);
    }

    public function testAMemberWhoIsNotTheHostIsForbiddenToEndThePartyAndItStaysActive(): void
    {
        $this->assertJsonResponse($this->authenticatedRequest('DELETE', self::URI . $this->party, $this->member), 403);

        $session = $this->session($this->host);
        self::assertTrue($session['isActive']);
        self::assertSame($this->host->getPublicId()->toString(), $session['hostUserId']);
    }

    /** @return iterable<string, array{bool}> whether the named user exists */
    public static function targetsOfAMember(): iterable
    {
        yield 'the host' => [true];
        // The same answer as for a user who exists, so it does not say which public IDs are users.
        yield 'an unknown user' => [false];
    }

    #[DataProvider('targetsOfAMember')]
    public function testAMemberWhoIsNotTheHostIsForbiddenToTransferTheParty(bool $targetExists): void
    {
        $target = $targetExists ? $this->host->getPublicId() : new PublicId();

        $this->assertJsonResponse($this->transfer($this->member, $target), 403);

        self::assertSame($this->host->getPublicId()->toString(), $this->session($this->host)['hostUserId']);
    }

    public function testTheHostCannotHandThePartyToThemself(): void
    {
        $this->assertJsonResponse($this->transfer($this->host, $this->host->getPublicId()), 422);

        self::assertSame($this->host->getPublicId()->toString(), $this->session($this->host)['hostUserId']);
        self::assertEquals(
            [$this->host->getPublicId()->toString() => 'host', $this->member->getPublicId()->toString() => 'member'],
            $this->roles(),
            'The host still holds the host role.',
        );
    }

    public function testTheHostCannotHandThePartyToAUserWhoIsNotAMember(): void
    {
        $outsider = $this->viewer($this->library);

        $this->assertJsonResponse($this->transfer($this->host, $outsider->getPublicId()), 422);

        self::assertSame($this->host->getPublicId()->toString(), $this->session($this->host)['hostUserId']);
    }

    public function testTheHostNamingAnUnknownUserIsToldTheUserIsNotFound(): void
    {
        $error = $this->assertJsonResponse($this->transfer($this->host, new PublicId()), 404, 'error')['error'];

        self::assertSame('User not found.', $error['message']);
        self::assertSame($this->host->getPublicId()->toString(), $this->session($this->host)['hostUserId']);
    }

    public function testTheHostHandsThePartyToAMemberWhoAloneMayThenEndIt(): void
    {
        $this->assertJsonResponse($this->transfer($this->host, $this->member->getPublicId()), 200);

        self::assertSame($this->member->getPublicId()->toString(), $this->session($this->host)['hostUserId']);
        self::assertEquals(
            [$this->host->getPublicId()->toString() => 'member', $this->member->getPublicId()->toString() => 'host'],
            $this->roles(),
        );

        $this->assertJsonResponse($this->authenticatedRequest('DELETE', self::URI . $this->party, $this->host), 403);
        self::assertTrue($this->session($this->host)['isActive']);

        $this->assertJsonResponse($this->authenticatedRequest('DELETE', self::URI . $this->party, $this->member), 200);
        self::assertFalse($this->session($this->host)['isActive']);
    }

    public function testTheHostCannotHandThePartyToAMemberWhoMayNotHost(): void
    {
        $this->forbidHosting($this->member);

        $error = $this->assertJsonResponse($this->transfer($this->host, $this->member->getPublicId()), 409, 'error')['error'];

        self::assertSame('The new host may not host parties. Choose another member.', $error['message']);
        self::assertSame('party_may_not_host', $error['details']['reason']);
        self::assertSame($this->host->getPublicId()->toString(), $this->session($this->host)['hostUserId']);
    }

    public function testTheHostOfAnEndedPartyHandsItToNobody(): void
    {
        $this->assertJsonResponse($this->authenticatedRequest('DELETE', self::URI . $this->party, $this->host), 200);

        $error = $this->assertJsonResponse($this->transfer($this->host, $this->member->getPublicId()), 409, 'error')['error'];

        self::assertSame(['reason' => 'party_ended'], $error['details']);
    }

    public function testAHostTransferIsATurnThatAdvancesThePartysRevision(): void
    {
        $revision = $this->session($this->host)['revision'];

        $this->assertJsonResponse($this->transfer($this->host, $this->member->getPublicId()), 200);

        self::assertSame($revision + 1, $this->session($this->member)['revision']);
    }

    public function testTheHostRemovesAMemberWhoIsBarredUntilInvitedAgain(): void
    {
        $revision = $this->session($this->host)['revision'];

        $this->assertNoContent($this->remove($this->host, $this->member->getPublicId()));

        self::assertSame([$this->host->getPublicId()->toString() => 'host'], $this->roles());
        self::assertSame($revision + 1, $this->session($this->host)['revision']);
        $preview = $this->preview($this->member);
        self::assertSame(['barred', 'removed_by_host'], [$preview['status'], $preview['barSource']]);
        $refused = $this->assertJsonResponse($this->authenticatedRequest('POST', self::URI . $this->party . '/join', $this->member), 409, 'error')['error'];
        self::assertSame(['reason' => 'party_removed_by_host'], $refused['details']);

        $this->invite($this->host, $this->member, $this->party);

        self::assertSame('member', $this->join($this->member, $this->party)['role']);
    }

    public function testRemovingAnInvitedUserWhoNeverJoinedOnlyWithdrawsTheInvitation(): void
    {
        $outsider = $this->viewer($this->library);
        $this->invite($this->host, $outsider, $this->party);

        $this->assertNoContent($this->remove($this->host, $outsider->getPublicId()));

        self::assertSame('can_ask', $this->preview($outsider)['status']);
    }

    public function testOnlyTheHostRemovesAndNeverThemself(): void
    {
        $this->assertJsonResponse($this->remove($this->member, $this->host->getPublicId()), 403);
        $this->assertJsonResponse($this->remove($this->member, new PublicId()), 403);
        $themself = $this->assertJsonResponse($this->remove($this->host, $this->host->getPublicId()), 422, 'error')['error'];
        self::assertSame('The host cannot remove themself. Leave the party instead.', $themself['message']);
        $unknown = $this->assertJsonResponse($this->remove($this->host, new PublicId()), 404, 'error')['error'];
        self::assertSame('User not found.', $unknown['message']);

        self::assertEquals(
            [$this->host->getPublicId()->toString() => 'host', $this->member->getPublicId()->toString() => 'member'],
            $this->roles(),
        );
    }

    public function testWhenTheHostLeavesTheEarliestJoinedMemberWhoMayHostTakesOver(): void
    {
        // The member joined first, but as a guest they may not host; the next to join may.
        $this->markGuest($this->member);
        $successor = $this->viewer($this->library);
        $this->invite($this->host, $successor, $this->party);
        $this->join($successor, $this->party);

        $this->assertJsonResponse($this->authenticatedRequest('POST', self::URI . $this->party . '/leave', $this->host), 200);

        $session = $this->session($successor);
        self::assertTrue($session['isActive']);
        self::assertSame($successor->getPublicId()->toString(), $session['hostUserId']);
    }

    public function testWhenTheHostLeavesAStoppedPartyAndNobodyLeftMayHostThePartyEnds(): void
    {
        $this->markGuest($this->member);
        $forbidden = $this->viewer($this->library);
        $this->forbidHosting($forbidden);
        $this->invite($this->host, $forbidden, $this->party);
        $this->join($forbidden, $this->party);

        $this->assertJsonResponse($this->authenticatedRequest('POST', self::URI . $this->party . '/leave', $this->host), 200);

        self::assertFalse($this->session($this->member)['isActive']);
    }

    private function transfer(User $caller, PublicId $target): Response
    {
        return $this->authenticatedRequest(
            'POST',
            self::URI . $this->party . '/members/transfer-host',
            $caller,
            ['newHostUserId' => $target->toString()],
        );
    }

    private function remove(User $caller, PublicId $target): Response
    {
        return $this->authenticatedRequest('DELETE', self::URI . $this->party . '/members/' . $target->toString(), $caller);
    }

    /** @return array<string, mixed> */
    private function preview(User $user): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('GET', self::URI . $this->party . '/preview', $user), 200, 'data')['data'];
    }

    private function forbidHosting(User $user): void
    {
        $changed = $this->authenticatedRequest(
            'PUT',
            '/api/admin/users/' . $user->getPublicId()->toString() . '/settings/party.may_host',
            $this->createSuperAdminUser(),
            ['value' => false],
        );

        $this->assertJsonResponse($changed, 200);
    }

    private function markGuest(User $user): void
    {
        $this->entityManager->getConnection()->executeStatement(
            "UPDATE users SET guest = true, guest_expires_at = now() + interval '1 day' WHERE id = ?",
            [$user->getId()->toString()],
        );
        $this->entityManager->clear();
    }

    private function assertNoContent(Response $response): void
    {
        self::assertSame(204, $response->getStatusCode(), (string) $response->getContent());
    }

    /** @return array<string, mixed> the party as one of its members reads it */
    private function session(User $member): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('GET', self::URI . $this->party, $member), 200, 'data')['data'];
    }

    /** @return array<string, string> the members' roles by user public ID */
    private function roles(): array
    {
        return array_column($this->session($this->host)['members'], 'role', 'userId');
    }
}
