<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Port;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\SearchResult;
use App\SpokenAudio\Application\Query\EpisodeDetail;
use App\SpokenAudio\Application\Query\EpisodeReview;
use App\SpokenAudio\Application\Query\ShowDetail;
use App\SpokenAudio\Application\Query\ShowSummary;

/** What administrators see of all podcasts, whatever libraries they are members of. */
interface PodcastCatalogReadInterface
{
    /**
     * Shows of which an episode is there. Every word of the query is part of the title or the author.
     *
     * @return SearchResult its items are {@see ShowSummary}
     */
    public function shows(SearchOptions $options, ?PublicId $library = null): SearchResult;

    /** Also answers a show without an episode that is there. */
    public function show(PublicId $id): ?ShowDetail;

    /** @return ?SearchResult the episodes of a show, the newest first, also those that are gone; its items are {@see EpisodeDetail}. Null for an unknown show */
    public function episodesOf(PublicId $show, SearchOptions $options): ?SearchResult;

    public function episode(PublicId $id): ?EpisodeDetail;

    /**
     * Episodes that cannot be played, and those whose date only the time of their file tells.
     *
     * @return SearchResult its items are {@see EpisodeReview}
     */
    public function reviews(SearchOptions $options): SearchResult;
}
