<?php

declare(strict_types=1);

namespace App\Activity\Application\CommandHandler;

use App\Activity\Application\Command\ReportEpisodeCreditsCommand;
use App\Activity\Application\DTO\EpisodeAdvanceProgress;
use App\Activity\Application\Port\EpisodeAdvanceProgressPortInterface;
use App\Activity\Application\Port\ViewingMemberLockInterface;
use App\Catalog\Application\Port\MemberViewingReadInterface;
use App\Catalog\Application\Port\WatchableTitlePortInterface;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Party\Application\Port\WatchMembershipPortInterface;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Gives a member who watches together with the one who plays the episode what the automatic
 * advance at its credits gives the player, in one transaction: the episode's watched mark, its
 * cleared resume position, the member's own next episode seeded and their series progress
 * completed through it. Every write carries the report's observation time, and the stored rows
 * keep the later of two times, so the same report sent again writes what it wrote before.
 *
 * The member's `users` row is locked first, in the order an account deletion locks it before
 * cascading to the viewing rows.
 */
final readonly class ReportEpisodeCreditsHandler
{
    /** A position this close before the credits has reached them, as it has for an advance. */
    private const float BOUNDARY_TOLERANCE_SECONDS = 1.0;

    public function __construct(
        private TransactionPortInterface $transaction,
        private ViewingMemberLockInterface $members,
        private MemberViewingReadInterface $catalog,
        private LibraryReadScopeProviderInterface $scopes,
        private WatchableTitlePortInterface $titles,
        private WatchMembershipPortInterface $parties,
        private EpisodeAdvanceProgressPortInterface $progress,
        private ClockInterface $clock,
    ) {}

    #[AsMessageHandler]
    public function __invoke(ReportEpisodeCreditsCommand $command): void
    {
        if (!is_finite($command->positionSeconds) || $command->positionSeconds < 0) {
            throw new InvalidInputException('The playback position must be a finite nonnegative number.');
        }
        $receivedAt = $this->clock->now();
        $reportedAt = $command->reportedAt > $receivedAt ? $receivedAt : $command->reportedAt;

        $this->transaction->run(function () use ($command, $reportedAt): void {
            if (!$this->members->hold($command->memberId)) {
                throw new NotFoundException('The member no longer exists.');
            }
            $candidate = $this->catalog->successor(
                $command->memberId,
                $command->episodePublicId,
                $command->videoPublicId,
                $this->scopes->forUser($command->memberId),
            ) ?? throw new NotFoundException('The episode is unavailable.');
            $credits = $candidate['creditsStartSeconds'] ?? throw new ConflictException('This episode has no attributable credits boundary.');
            if ($command->positionSeconds + self::BOUNDARY_TOLERANCE_SECONDS < $credits) {
                throw new ConflictException('The playback position has not reached the credits.');
            }
            $next = $candidate['successor'] ?? throw new ConflictException('The member has no next episode to advance to.');
            $targetVideo = PublicId::fromString($next['videoId']);
            $targetEpisode = PublicId::fromString($next['titleId']);
            $sameFile = $targetVideo->toString() === $command->videoPublicId->toString();
            $start = $candidate['successorStartSeconds'];
            if ($sameFile && $start === null) {
                throw new ConflictException('The next episode has no attributable internal start.');
            }
            if ($this->watchesInParty($command->memberId, $command->videoPublicId, $command->episodePublicId, $targetVideo, $targetEpisode)) {
                return;
            }

            $this->progress->acknowledge(new EpisodeAdvanceProgress(
                $command->memberId,
                $command->videoPublicId,
                $command->episodePublicId,
                $targetVideo,
                $targetEpisode,
                $reportedAt,
                $sameFile ? max((float) $start, $command->positionSeconds) : $next['positionSeconds'],
            ));
        });
    }

    /** Party playback records no resume position, so a party's current item is credited by the party. */
    private function watchesInParty(Uuid $memberId, PublicId $video, PublicId $episode, PublicId $targetVideo, PublicId $targetEpisode): bool
    {
        $source = $this->titles->forProgress($memberId, $video, 'episode', $episode)
            ?? throw new NotFoundException('The episode is unavailable.');
        $target = $this->titles->forProgress($memberId, $targetVideo, 'episode', $targetEpisode)
            ?? throw new NotFoundException('The next episode is unavailable.');

        return $this->parties->isWatching($memberId, $source->videoId) || $this->parties->isWatching($memberId, $target->videoId);
    }
}
