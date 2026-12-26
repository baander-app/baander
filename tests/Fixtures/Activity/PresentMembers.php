<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Activity;

use App\Activity\Application\Port\ViewingMemberLockInterface;
use App\Shared\Domain\Model\Uuid;

/** Finds every member's account, for unit tests, except those it is given as gone. */
final readonly class PresentMembers implements ViewingMemberLockInterface
{
    /** @var list<string> */
    private array $gone;

    public function __construct(Uuid ...$gone)
    {
        $this->gone = array_map(static fn (Uuid $member): string => $member->toString(), array_values($gone));
    }

    #[\Override]
    public function hold(Uuid $memberId): bool
    {
        return !in_array($memberId->toString(), $this->gone, true);
    }
}
