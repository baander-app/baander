<?php

declare(strict_types=1);

namespace App\Activity\Application\CommandHandler;

use App\Activity\Application\Command\RecordPartyHistoryCommand;
use App\Activity\Application\Command\RecordPlayCommand;
use App\Activity\Application\Port\SongPlayRowsInterface;
use App\Activity\Application\Port\ViewingMemberLockInterface;
use App\Activity\Domain\Model\WatchedMark;
use App\Activity\Domain\Repository\ResumePositionRepositoryInterface;
use App\Activity\Domain\Repository\WatchedMarkRepositoryInterface;
use App\Catalog\Application\Dto\WatchableTarget;
use App\Catalog\Application\Port\SongLookupInterface;
use App\Catalog\Application\Port\WatchableTitlePortInterface;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Uuid;
use App\UserPreference\Application\Port\UserSettingsContractInterface;
use DateTimeImmutable;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Writes a party item that played to its end into the history of each member who followed it,
 * counts party playback in their history, and has the item in one of their own libraries: a
 * video marks its episodes or movie watched at the item's end and clears their resume positions,
 * as a mark by hand does, and a song is recorded as a play. Nothing else of party playback
 * reaches a member's history.
 */
final readonly class RecordPartyHistoryHandler
{
    /** The Party context's user setting "Count party playback in history". */
    private const string COUNT_IN_HISTORY = 'party.count_in_history';

    public function __construct(
        private UserSettingsContractInterface $settings,
        private ViewingMemberLockInterface $members,
        private WatchableTitlePortInterface $titles,
        private WatchedMarkRepositoryInterface $marks,
        private ResumePositionRepositoryInterface $positions,
        private SongPlayRowsInterface $plays,
        private LibraryReadScopeProviderInterface $scopes,
        private SongLookupInterface $songs,
        private MessageBusInterface $bus,
        private TransactionPortInterface $transaction,
    ) {}

    #[AsMessageHandler]
    public function __invoke(RecordPartyHistoryCommand $command): void
    {
        $members = array_values(array_filter($command->memberIds, $this->countsPartyPlayback(...)));
        // Two parties with the same members take the members' locks on a title in one order.
        usort($members, static fn (Uuid $a, Uuid $b): int => strcmp($a->toString(), $b->toString()));
        if ($members === []) {
            return;
        }

        $this->transaction->run(function () use ($command, $members): void {
            if ($command->songId !== null) {
                // All rows this transaction raises, in the order in which an album merge locks them.
                // Taken member by member, they could deadlock with the merge, and the redelivery
                // would find the song it merged gone.
                $this->plays->lock($command->songId, $members);
            }
            if ($command->videoId !== null) {
                // A deletion of one of these titles locks the rows that a member has of it after it.
                $this->titles->lockTitlesOf($command->videoId);
            }
            foreach ($members as $member) {
                if ($command->videoId !== null) {
                    $this->markWatched($member, $command->videoId, $command->endedAt);
                }
                if ($command->songId !== null) {
                    $this->recordPlay($member, $command->songId);
                }
            }
        });
    }

    private function countsPartyPlayback(Uuid $member): bool
    {
        return $this->settings->setting($member->toString(), self::COUNT_IN_HISTORY)->value === true;
    }

    private function markWatched(Uuid $member, Uuid $videoId, DateTimeImmutable $endedAt): void
    {
        $owned = $this->members->hold($member) ? $this->titles->forVideo($member, $videoId) : null;
        if ($owned === null) {
            return;
        }

        $marks = array_map(
            static fn (WatchableTarget $target): WatchedMark => $target->kind === 'episode'
                ? WatchedMark::episode($member, $target->id, $endedAt)
                : WatchedMark::movie($member, $target->id, $endedAt),
            $owned->targets,
        );
        $this->marks->saveMany($marks);
        $this->positions->clear($member, $owned->videoIds, $endedAt);
    }

    private function recordPlay(Uuid $member, Uuid $songId): void
    {
        if ($this->songs->visibleSongIds([$songId], $this->scopes->forUser($member)) === []) {
            return;
        }

        $this->bus->dispatch(new RecordPlayCommand(userId: $member, songId: $songId));
    }
}
