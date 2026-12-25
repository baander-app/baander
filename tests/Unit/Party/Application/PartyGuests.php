<?php

declare(strict_types=1);

namespace App\Tests\Unit\Party\Application;

use App\Party\Application\Port\PartyInvitationPortInterface;
use App\Party\Application\Port\PartyPublicIdentityPortInterface;
use App\Party\Application\Port\PartyUserLockPortInterface;
use App\Party\Application\Service\PartyGuestList;
use App\Party\Domain\Model\PartyBar;
use App\Party\Domain\Model\PartyInvitation;
use App\Party\Domain\Model\PartyJoinRequest;
use App\Party\Domain\Model\PartyParticipant;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\Repository\PartyBarRepositoryInterface;
use App\Party\Domain\Repository\PartyJoinRequestRepositoryInterface;
use App\Party\Domain\Repository\PartyRoomMemberRepositoryInterface;
use App\Party\Domain\ValueObject\BarSource;
use App\Party\Domain\ValueObject\InvitationStanding;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Who may come into one party, kept in memory for the handler tests: the users by name with
 * their public IDs, the invitations, bars and requests to join, and which accounts are disabled
 * or gone. Every read and write the code under test makes passes the guard first, and every user
 * row lock is logged in `$locks`.
 */
final class PartyGuests
{
    /** @var array<string, Uuid> by name */
    public array $userIds = [];
    /** @var array<string, PublicId> by name, with one for `unknown` that nobody has */
    public array $publicIds = [];
    /** @var array<string, InvitationStanding> the invited users' standings, by user ID */
    public array $invited = [];
    /** @var array<string, PartyBar> by user ID */
    public array $bars = [];
    /** @var array<string, PartyJoinRequest> by user ID */
    public array $requests = [];
    /** @var array<string, true> accounts that are disabled, by user ID */
    public array $disabled = [];
    /** @var array<string, true> accounts deleted after their public ID was looked up, by user ID */
    public array $gone = [];
    /** @var list<array{string, string}> each user row lock taken, as its kind (`join` or `reference`) and the user's name */
    public array $locks = [];

    /**
     * @param list<string>      $names
     * @param ?\Closure(): void $guard runs before every read and write the code under test makes
     */
    public function __construct(array $names, public readonly Uuid $sessionId, private readonly ?\Closure $guard = null)
    {
        foreach ($names as $name) {
            $this->userIds[$name] = Uuid::v4();
            $this->publicIds[$name] = new PublicId();
        }
        $this->publicIds['unknown'] = new PublicId();
    }

    public function guestList(EventDispatcherInterface $events): PartyGuestList
    {
        return new PartyGuestList($this->invitations(), $this->barStore(), $this->requestStore(), $this->userLocks(), $this->identities(), $events, self::roomlessParty());
    }

    public function invite(string $name, InvitationStanding $standing = InvitationStanding::Open): void
    {
        $this->invited[$this->userIds[$name]->toString()] = $standing;
    }

    public function bar(string $name, BarSource $source): void
    {
        $this->bars[$this->userIds[$name]->toString()] = PartyBar::impose($this->userIds[$name], $this->sessionId, $source);
    }

    public function ask(string $name, \DateTimeImmutable $at): void
    {
        $this->requests[$this->userIds[$name]->toString()] = PartyJoinRequest::ask($this->userIds[$name], $this->sessionId, $at);
    }

    /** @return list<string> the names of the invited users, in naming order */
    public function invitedNames(): array
    {
        return $this->names($this->invited);
    }

    /** @return array<string, string> the bar sources, by the barred users' names */
    public function barSources(): array
    {
        $sources = [];
        foreach ($this->names($this->bars) as $name) {
            $sources[$name] = $this->bars[$this->userIds[$name]->toString()]->getSource()->value;
        }

        return $sources;
    }

    /** @return list<string> the names of the users with a stored request, lapsed or not */
    public function requestNames(): array
    {
        return $this->names($this->requests);
    }

    public function nameOf(Uuid $userId): string
    {
        return array_search($userId, $this->userIds, false) ?: throw new \LogicException('No user has the ID.');
    }

    public function invitations(): PartyInvitationPortInterface
    {
        return new readonly class ($this) implements PartyInvitationPortInterface {
            public function __construct(private PartyGuests $guests)
            {
            }

            public function invite(Uuid $userId, Uuid $sessionId): bool
            {
                $this->guests->touch($sessionId);
                $held = $this->guests->invited[$userId->toString()] ?? null;
                $this->guests->invited[$userId->toString()] = InvitationStanding::Open;

                return $held !== InvitationStanding::Open;
            }

            public function revoke(Uuid $userId, Uuid $sessionId): bool
            {
                $this->guests->touch($sessionId);
                $held = isset($this->guests->invited[$userId->toString()]);
                unset($this->guests->invited[$userId->toString()]);

                return $held;
            }

            public function decline(Uuid $userId, Uuid $sessionId, \DateTimeImmutable $at): void
            {
                $this->answer($userId, $sessionId, InvitationStanding::Declined);
            }

            public function reopen(Uuid $userId, Uuid $sessionId): void
            {
                $this->answer($userId, $sessionId, InvitationStanding::Open);
            }

            public function standing(Uuid $userId, Uuid $sessionId): ?InvitationStanding
            {
                $this->guests->touch($sessionId);

                return $this->guests->invited[$userId->toString()] ?? null;
            }

            public function countBySession(Uuid $sessionId): int
            {
                $this->guests->touch($sessionId);

                return count($this->guests->invited);
            }

            private function answer(Uuid $userId, Uuid $sessionId, InvitationStanding $standing): void
            {
                $this->guests->touch($sessionId);
                if (isset($this->guests->invited[$userId->toString()])) {
                    $this->guests->invited[$userId->toString()] = $standing;
                }
            }
        };
    }

    /** The party has no party room, so nothing reads or writes a room's list. */
    private static function roomlessParty(): PartyRoomMemberRepositoryInterface
    {
        return new readonly class implements PartyRoomMemberRepositoryInterface {
            public function remember(Uuid $roomId, Uuid $userId, \DateTimeImmutable $at): never
            {
                throw new \LogicException('The party has no room.');
            }

            public function forget(Uuid $roomId, Uuid $userId): never
            {
                throw new \LogicException('The party has no room.');
            }

            public function remembers(Uuid $roomId, Uuid $userId): never
            {
                throw new \LogicException('The party has no room.');
            }
        };
    }

    /** Runs the guard for a read or write of the party's rows. */
    public function touch(Uuid $sessionId): void
    {
        if (!$sessionId->equals($this->sessionId)) {
            throw new \LogicException('The row belongs to another party.');
        }
        $this->guard?->__invoke();
    }

    private function barStore(): PartyBarRepositoryInterface
    {
        return new readonly class ($this) implements PartyBarRepositoryInterface {
            public function __construct(private PartyGuests $guests)
            {
            }

            public function save(PartyBar $bar): void
            {
                $this->guests->touch($bar->getSessionId());
                $this->guests->bars[$bar->getUserId()->toString()] = $bar;
            }

            public function findByUserAndSession(Uuid $userId, Uuid $sessionId): ?PartyBar
            {
                $this->guests->touch($sessionId);

                return $this->guests->bars[$userId->toString()] ?? null;
            }

            public function delete(PartyBar $bar): void
            {
                $this->guests->touch($bar->getSessionId());
                unset($this->guests->bars[$bar->getUserId()->toString()]);
            }
        };
    }

    public function requestStore(): PartyJoinRequestRepositoryInterface
    {
        return new readonly class ($this) implements PartyJoinRequestRepositoryInterface {
            public function __construct(private PartyGuests $guests)
            {
            }

            public function save(PartyJoinRequest $request): void
            {
                $this->guests->touch($request->getSessionId());
                $this->guests->requests[$request->getUserId()->toString()] = $request;
            }

            public function findByUserAndSession(Uuid $userId, Uuid $sessionId): ?PartyJoinRequest
            {
                $this->guests->touch($sessionId);

                return $this->guests->requests[$userId->toString()] ?? null;
            }

            public function delete(PartyJoinRequest $request): void
            {
                $this->guests->touch($request->getSessionId());
                unset($this->guests->requests[$request->getUserId()->toString()]);
            }
        };
    }

    public function userLocks(): PartyUserLockPortInterface
    {
        return new readonly class ($this) implements PartyUserLockPortInterface {
            public function __construct(private PartyGuests $guests)
            {
            }

            public function holdForJoin(Uuid $userId): bool
            {
                $this->guests->locks[] = ['join', $this->guests->nameOf($userId)];

                return !isset($this->guests->gone[$userId->toString()]) && !isset($this->guests->disabled[$userId->toString()]);
            }

            public function holdForReference(Uuid $userId): bool
            {
                $this->guests->locks[] = ['reference', $this->guests->nameOf($userId)];

                return !isset($this->guests->gone[$userId->toString()]);
            }
        };
    }

    public function identities(): PartyPublicIdentityPortInterface
    {
        return new readonly class ($this) implements PartyPublicIdentityPortInterface {
            public function __construct(private PartyGuests $guests)
            {
            }

            public function session(SyncedPartySession $session, \DateTimeImmutable $observedAt, ?array $participants = null, ?Uuid $viewer = null): never
            {
                throw new \LogicException('Not read by the handlers.');
            }

            public function member(PartyParticipant $participant, SyncedPartySession $session, ?Uuid $viewer = null): never
            {
                throw new \LogicException('Not read by the handlers.');
            }

            public function members(array $participants, SyncedPartySession $session, ?Uuid $viewer = null): never
            {
                throw new \LogicException('Not read by the handlers.');
            }

            public function recapItems(SyncedPartySession $session): never
            {
                throw new \LogicException('Not read by the handlers.');
            }

            /** @param list<PartyInvitation> $invitations */
            public function invitations(array $invitations): never
            {
                throw new \LogicException('Not read by the handlers.');
            }

            public function userId(PublicId $publicId): Uuid
            {
                foreach ($this->guests->userIds as $name => $id) {
                    if ($this->guests->publicIds[$name]->equals($publicId)) {
                        return $id;
                    }
                }

                throw new NotFoundException('User not found.');
            }

            public function userPublicId(Uuid $id): PublicId
            {
                return $this->guests->publicIds[$this->guests->nameOf($id)];
            }

            public function userName(Uuid $id): string
            {
                return ucfirst($this->guests->nameOf($id));
            }
        };
    }

    /**
     * @param array<string, mixed> $rows by user ID
     *
     * @return list<string> the names of the users who hold a row, in naming order
     */
    private function names(array $rows): array
    {
        return array_keys(array_filter($this->userIds, static fn (Uuid $id): bool => isset($rows[$id->toString()])));
    }
}
