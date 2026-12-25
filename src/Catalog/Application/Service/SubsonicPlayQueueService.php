<?php

declare(strict_types=1);

namespace App\Catalog\Application\Service;

use App\Activity\Application\DTO\SavedPlayQueue;
use App\Activity\Application\Port\SavedPlayQueueInterface;
use App\Catalog\Application\Dto\SubsonicMember;
use App\Catalog\Application\Port\SubsonicCatalogReadInterface;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\Uuid;
use Psr\Clock\ClockInterface;

/** The one play queue that a member's Subsonic clients hand to each other. */
final readonly class SubsonicPlayQueueService
{
    public function __construct(
        private SavedPlayQueueInterface $queues,
        private SubsonicCatalogReadInterface $catalog,
        private SubsonicEntryWriter $entries,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param list<string> $songs    public IDs; those of no song the member can see are left out
     * @param int          $current  the place of the current song in $songs, from zero
     * @param int          $position in the current song, in milliseconds
     *
     * @throws InvalidInputException when the queue is too long
     * @throws NotFoundException     when none of the songs can be used; the queue saved before stays
     */
    public function save(array $songs, int $current, int $position, string $client, SubsonicMember $member): void
    {
        if ($songs === []) {
            $this->queues->clear($member->id);

            return;
        }
        if (count($songs) > SavedPlayQueue::MAXIMUM_SONGS) {
            throw new InvalidInputException(sprintf('A play queue has at most %d songs.', SavedPlayQueue::MAXIMUM_SONGS));
        }

        $queue = SavedPlayQueue::fromUsable(
            $this->catalog->songIdsByPublicId($songs, $member->scope),
            $current,
            $position,
            mb_substr($client, 0, SavedPlayQueue::MAXIMUM_CLIENT_NAME),
            $this->clock->now(),
        ) ?? throw new NotFoundException('None of the songs was found.');
        $this->queues->save($member->id, $queue);
    }

    /** @return array<string, mixed> with the current song's place, or without a song when no queue is saved */
    public function byIndex(SubsonicMember $member): array
    {
        return $this->entry($member, static fn (SavedPlayQueue $queue): array => ['currentIndex' => $queue->current]);
    }

    /** @return array<string, mixed> with the current song's ID, or without a song when no queue is saved */
    public function bySong(SubsonicMember $member): array
    {
        return $this->entry($member, static fn (SavedPlayQueue $queue, array $songs): array => ['current' => $songs[$queue->current]['id']]);
    }

    /**
     * @param \Closure(SavedPlayQueue, non-empty-list<array<string, mixed>>): array<string, mixed> $current
     *
     * @return array<string, mixed>
     */
    private function entry(SubsonicMember $member, \Closure $current): array
    {
        $saved = $this->queues->find($member->id);
        $entries = $saved === null ? [] : $this->entries->songsById($saved->songs, $member);
        $queue = $saved?->filter(static fn (Uuid $song): bool => isset($entries[$song->toString()]));
        $songs = array_map(static fn (Uuid $song): array => $entries[$song->toString()], $queue->songs ?? []);

        return [
            ...SubsonicEntryMapper::playQueue($queue, $member),
            ...($queue === null || $songs === [] ? [] : $current($queue, $songs)),
            'entry' => $songs,
        ];
    }
}
