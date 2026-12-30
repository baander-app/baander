<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Port;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\SearchResult;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\SpokenAudio\Application\Query\HeardShow;
use App\SpokenAudio\Application\Query\ListenedEpisode;
use App\SpokenAudio\Application\Query\ListenedEpisodeDetail;
use App\SpokenAudio\Application\Query\ShowListing;
use App\SpokenAudio\Application\Query\ShowSummary;

/** What members see of the podcasts in the libraries that they can open: the episodes that are there and play, and the shows that have one. */
interface MemberPodcastsInterface
{
    /**
     * Every word of the query is part of the title or the author.
     *
     * @return SearchResult its items are {@see ShowSummary}
     */
    public function shows(ShowListing $listing, LibraryReadScope $scope): SearchResult;

    public function show(PublicId $id, LibraryReadScope $scope, Uuid $member): ?HeardShow;

    /**
     * The episodes of a show in the order that the member chose for it, the newest first without a choice.
     * Every word of the query is part of the title.
     *
     * @return ?SearchResult its items are {@see ListenedEpisode}; null when {@see show()} has no such show either
     */
    public function episodesOf(PublicId $show, SearchOptions $options, LibraryReadScope $scope, Uuid $member): ?SearchResult;

    /**
     * The episodes of all shows, the newest first. Every word of the query is part of the title, or of the
     * show's title or author.
     *
     * @return SearchResult its items are {@see ListenedEpisode}
     */
    public function episodes(SearchOptions $options, LibraryReadScope $scope, Uuid $member, ?PublicId $library = null): SearchResult;

    public function episode(PublicId $id, LibraryReadScope $scope, Uuid $member): ?ListenedEpisodeDetail;

    /**
     * Started episodes, the last played first. Of a show that the member hears the oldest first and has no
     * started episode in, the one that follows the last finished one.
     *
     * @return SearchResult its items are {@see ListenedEpisode}
     */
    public function continueListening(SearchOptions $options, LibraryReadScope $scope, Uuid $member): SearchResult;
}
