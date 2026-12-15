<?php

declare(strict_types=1);

namespace App\Tests\Functional\Party;

use App\Auth\Domain\Model\User;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoEntity;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Party\Application\Command\JoinPartySessionCommand;
use App\Party\Application\Exception\PartyNotFoundException;
use App\Party\Application\Exception\PartyRefusedException;
use App\Shared\Application\Exception\HandlerFailure;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Functional\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * The party socket answers a join whose failure is a NotFoundException as it answers an unknown
 * party, and any other failure with the refusal's reason. The Shared socket controller cannot
 * name PartyNotFoundException, so it matches the base class: every not-found cause of a join
 * must be PartyNotFoundException itself, and no refusal a NotFoundException at all. Each join
 * here goes through the command bus, as the socket's does.
 *
 * The party has its host and one member who was invited and joined; the outsider is neither.
 *
 * @phpstan-type OtherOutcome 'ended'|'barred'|'not invited'|'switched off'|'full'|'in another party'|'disabled'|'participation gone'
 */
final class PartyJoinNotFoundTest extends TestCase
{
    use PartyFixtures;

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

    /** @return iterable<string, array{'unknown party'|'party deleted'}> */
    public static function notFoundConditions(): iterable
    {
        yield 'an unknown party' => ['unknown party'];
        yield 'a party deleted between its lookup and its lock' => ['party deleted'];
    }

    /** @param 'unknown party'|'party deleted' $condition */
    #[DataProvider('notFoundConditions')]
    public function testEachNotFoundCauseOfAJoinIsThePartysNotFound(string $condition): void
    {
        $partyId = $this->partyId($this->party);
        $connection = $this->entityManager->getConnection();

        $cause = match ($condition) {
            'unknown party' => $this->joinCause($this->member, Uuid::v4()),
            'party deleted' => $this->joinCause($this->member, $partyId, before: static function () use ($connection, $partyId): void {
                $connection->executeStatement('DELETE FROM party_sessions WHERE id = ?', [$partyId->toString()]);
            }),
        };

        self::assertSame(PartyNotFoundException::class, $cause === null ? null : $cause::class);
    }

    /** @return iterable<string, array{OtherOutcome, ?string}> what each failure answers: its refusal's code or its class; null for a join */
    public static function otherOutcomes(): iterable
    {
        yield 'an ended party' => ['ended', 'party_ended'];
        yield 'a bar' => ['barred', 'party_removed_by_host'];
        yield 'no invitation' => ['not invited', 'party_not_invited'];
        yield 'parties switched off' => ['switched off', 'parties_switched_off'];
        yield 'a full party' => ['full', 'party_full'];
        yield 'a live part in another party' => ['in another party', 'party_in_another_party'];
        yield 'a disabled account' => ['disabled', AccessDeniedException::class];
        // Not a member any more, so the join is a new one, on the invitation the member keeps.
        yield 'a returning member whose participation row is gone' => ['participation gone', null];
    }

    /** @param OtherOutcome $condition */
    #[DataProvider('otherOutcomes')]
    public function testNoOtherOutcomeOfAJoinIsANotFound(string $condition, ?string $answer): void
    {
        $partyId = $this->partyId($this->party);
        [$joiner, $party] = match ($condition) {
            'ended' => $this->invited(function (): void {
                $this->assertJsonResponse($this->authenticatedRequest('DELETE', self::PARTY_SESSIONS_URI . $this->party, $this->host), 200);
            }),
            'barred' => $this->removedMember(),
            'not invited' => [$this->outsider, $partyId],
            'switched off' => $this->invited(function (): void {
                $switched = $this->authenticatedRequest('PATCH', '/api/admin/settings', $this->createSuperAdminUser(), ['settings' => ['party.enabled' => false]]);
                self::assertSame(200, $switched->getStatusCode(), (string) $switched->getContent());
            }),
            'full' => $this->fullParty(),
            'in another party' => $this->otherPartysInvitation(),
            'disabled' => $this->invited(function (): void {
                $this->entityManager->getConnection()->executeStatement('UPDATE users SET disabled = true WHERE id = ?', [$this->outsider->getId()->toString()]);
            }),
            'participation gone' => $this->goneParticipation(),
        };

        $cause = $this->joinCause($joiner, $party);

        self::assertNotInstanceOf(NotFoundException::class, $cause);
        self::assertSame($answer, $cause instanceof PartyRefusedException ? $cause->refusal->value : ($cause === null ? null : $cause::class));
    }

    /**
     * The cause of the user's join failing, after the step runs between the party's lookup and the
     * join; null when the join succeeds.
     */
    private function joinCause(User $user, Uuid $party, ?\Closure $before = null): ?\Throwable
    {
        if ($before !== null) {
            $before();
        }
        $bus = self::getContainer()->get(MessageBusInterface::class);
        self::assertInstanceOf(MessageBusInterface::class, $bus);

        try {
            $bus->dispatch(new JoinPartySessionCommand($user->getId(), $party));
        } catch (HandlerFailedException $failed) {
            return HandlerFailure::cause($failed);
        }

        return null;
    }

    /**
     * The outsider, invited to the test's party, after the change.
     *
     * @return array{User, Uuid}
     */
    private function invited(\Closure $change): array
    {
        $this->invite($this->host, $this->outsider, $this->party);
        $change();

        return [$this->outsider, $this->partyId($this->party)];
    }

    /** @return array{User, Uuid} the member, whose participation in the test's party was deleted */
    private function goneParticipation(): array
    {
        $partyId = $this->partyId($this->party);
        $this->entityManager->getConnection()->executeStatement(
            'DELETE FROM party_participants WHERE session_id = ? AND user_id = ?',
            [$partyId->toString(), $this->member->getId()->toString()],
        );

        return [$this->member, $partyId];
    }

    /** @return array{User, Uuid} the member, whom the host removed from the test's party */
    private function removedMember(): array
    {
        $removed = $this->authenticatedRequest('DELETE', $this->invitationUri($this->member, $this->party), $this->host);
        self::assertSame(204, $removed->getStatusCode(), (string) $removed->getContent());

        return [$this->member, $this->partyId($this->party)];
    }

    /** @return array{User, Uuid} the outsider, invited to another host's party of two places, which the two fill */
    private function fullParty(): array
    {
        $host = $this->viewer($this->library);
        $guest = $this->viewer($this->library);
        $party = $this->createParty($host, $this->video, maxMembers: 2);
        $this->invite($host, $guest, $party);
        $this->join($guest, $party);
        $this->invite($host, $this->outsider, $party);

        return [$this->outsider, $this->partyId($party)];
    }

    /** @return array{User, Uuid} the member, invited to another host's party while they take part in the test's */
    private function otherPartysInvitation(): array
    {
        $host = $this->viewer($this->library);
        $party = $this->createParty($host, $this->video);
        $this->invite($host, $this->member, $party);

        return [$this->member, $this->partyId($party)];
    }

    private function partyId(string $party): Uuid
    {
        $id = $this->entityManager->getConnection()->fetchOne('SELECT id FROM party_sessions WHERE public_id = ?', [$party]);
        self::assertIsString($id);

        return Uuid::fromString($id);
    }
}
