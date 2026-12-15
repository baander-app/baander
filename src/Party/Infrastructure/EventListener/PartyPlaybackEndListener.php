<?php

declare(strict_types=1);

namespace App\Party\Infrastructure\EventListener;

use App\Party\Domain\Event\MemberLeft;
use App\Party\Domain\Event\PartySessionEnded;
use App\Party\Domain\Event\PartyTimelineChanged;
use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\Port\PartyPlaybackEndPortInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Ends the members' transcode playbacks a party change took out of its playback grant: a leave or a
 * removal, the party's end, and the timeline leaving an item. The events arrive after the change
 * committed. An account's departure dispatches none of them: PartyDepartureFollowUp ends a disabled
 * member's playbacks after the disable commits, and a deletion's cascade removes the member's
 * transcode sessions.
 */
final readonly class PartyPlaybackEndListener
{
    public function __construct(
        private PartyPlaybackEndPortInterface $playbacks,
        private LoggerInterface $logger,
    ) {
    }

    #[AsEventListener(event: MemberLeft::class)]
    public function onMemberLeft(MemberLeft $event): void
    {
        $this->end($event->getSessionId());
    }

    #[AsEventListener(event: PartySessionEnded::class)]
    public function onPartySessionEnded(PartySessionEnded $event): void
    {
        $this->end($event->getSessionId());
    }

    #[AsEventListener(event: PartyTimelineChanged::class)]
    public function onPartyTimelineChanged(PartyTimelineChanged $event): void
    {
        $this->end($event->getSessionId());
    }

    private function end(Uuid $partyId): void
    {
        try {
            $this->playbacks->endUngranted($partyId);
        } catch (\Throwable $failure) {
            // The change has committed and its other listeners still run; the grant check refuses
            // the playback on its next segment request.
            $this->logger->warning('Ending the party playbacks its grant no longer covers failed.', ['party' => $partyId->toString(), 'exception' => $failure]);
        }
    }
}
