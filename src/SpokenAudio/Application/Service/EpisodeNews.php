<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Service;

use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Application\DTO\ShowBeforeFiling;
use App\SpokenAudio\Application\Port\EpisodeNewsStoreInterface;
use App\SpokenAudio\Domain\Event\NewEpisodesArrived;
use App\SpokenAudio\Domain\Model\PodcastShow;
use Psr\Clock\ClockInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/** Tells the members who want to know that a show got newer episodes, once for each filing. Runs inside its transaction. */
final readonly class EpisodeNews
{
    public function __construct(
        private EpisodeNewsStoreInterface $episodes,
        private LibraryReadScopeProviderInterface $scopes,
        private EventDispatcherInterface $events,
        private ClockInterface $clock,
    ) {}

    /** To be asked before anything is filed. Null for a show without episodes: all of a new show is no news. */
    public function before(Uuid $show): ?ShowBeforeFiling
    {
        $now = $this->clock->now();
        $newest = $this->episodes->newest($show, $now);

        return $newest === null ? null : new ShowBeforeFiling($show, $newest, $now);
    }

    public function tell(PodcastShow $show, ?ShowBeforeFiling $before): void
    {
        $newest = $before === null ? null : $this->episodes->since($before);
        if ($newest === null) {
            return;
        }
        $title = (string) $show->getFacts()->title;
        foreach ($this->episodes->listeners($show->getId()) as $member) {
            // The choice stays when a member can open the library no more.
            if ($this->scopes->forUser($member)->allows($show->getLibraryId())) {
                $this->events->dispatch(new NewEpisodesArrived($member, $show->getPublicId(), $title, $newest->id, $newest->title, $newest->count));
            }
        }
    }
}
