<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\VideoMatch;

use App\Catalog\Application\CommandHandler\VideoMatch\ApplyVideoMatchHandler;
use App\Catalog\Application\Dto\PreparedVideoMatchMetadata;
use App\Catalog\Application\Dto\ResolvedVideoMatch;
use App\Catalog\Application\Message\RefreshVideoMatchMessage;
use App\Catalog\Application\Port\EpisodeCreditsInterface;
use App\Catalog\Application\Port\VideoMatchRefreshStoreInterface;
use App\Catalog\Domain\Model\Movie;
use App\Catalog\Domain\Model\TvSeries;
use App\Catalog\Domain\Repository\MovieRepositoryInterface;
use App\Catalog\Domain\Repository\TvCatalogRepositoryInterface;
use App\Catalog\Infrastructure\VideoPlacementService;
use App\Metadata\Application\DTO\Video\VideoKind;
use App\Metadata\Application\DTO\Video\VideoProviderId;
use App\Metadata\Application\DTO\Video\VideoRequest;
use App\Shared\Application\Port\TransactionPortInterface;
use Psr\Clock\ClockInterface;

final readonly class VideoMatchRefresher implements VideoMatchRefreshStoreInterface
{
    public function __construct(
        private MovieRepositoryInterface $movies,
        private TvCatalogRepositoryInterface $catalog,
        private VideoPlacementService $placements,
        private VideoMatchRefreshReview $review,
        private TransactionPortInterface $transaction,
        private ClockInterface $clock,
        private ApplyVideoMatchHandler $metadata,
        private EpisodeCreditsInterface $credits,
    ) {}

    public function apply(
        RefreshVideoMatchMessage $message,
        VideoProviderId $provider,
        VideoRequest $request,
        ResolvedVideoMatch $match,
        ?PreparedVideoMatchMetadata $prepared,
    ): bool {
        $entry = $match->metadata->entry;
        $missingOrdering = $message->kind === VideoKind::Series && !$match->metadata->hasOrdering($match->ordering);
        if ($request->titleId?->equals($message->titleId) !== true || $message->kind !== $request->kind
            || $request->ordering !== $match->ordering || ($request->externalIds[$provider->value] ?? null) !== $entry->id
            || ($prepared === null && !$missingOrdering)
            || ($prepared !== null && ($prepared->metadata !== $match->metadata || $request->libraryId?->equals($prepared->libraryId) !== true))
        ) {
            return false;
        }

        $title = $this->transaction->run(function () use ($message, $request, $provider, $match, $entry, $prepared): Movie|TvSeries|null {
            $titleId = $message->titleId;
            $kind = $message->kind;
            $title = $kind === VideoKind::Series ? $this->catalog->lockSeriesForPlacement($titleId) : $this->movies->lockForPlacement($titleId);
            if ($title === null || $request->libraryId?->equals($title->getLibraryId()) !== true
                || $title->getMatchedProvider() !== $provider->value || $title->getProviderId() !== $entry->id
                || ($title instanceof TvSeries && $title->getOrdering() !== $request->ordering)
            ) {
                return null;
            }
            if (!$this->review->lockForRefresh($kind, $titleId, $message->requestedAt)) {
                return null;
            }
            $writeTitle = function () use ($title, $kind, $provider, $entry, $prepared): void {
                if ($prepared === null) {
                    throw new \LogicException('The refresh has no prepared metadata.');
                }
                $externalIds = array_replace($title->getExternalIds(), $entry->externalIds, [$provider->value => $entry->id]);
                $title->match($provider->value, $entry->id, $externalIds, $title->isHandMatched());
                if ($title instanceof Movie) {
                    $this->movies->saveMatchIdentity($title);
                } else {
                    $this->catalog->saveSeries($title);
                }
                $this->metadata->apply($title, $provider, $prepared);
                $this->catalog->flush();
                $this->review->recordRefreshed($kind, $title->getId(), $this->clock->now());
                if ($title instanceof TvSeries) {
                    $prepared->episodeCreditsDueAt = $this->credits->announce($title, $prepared->episodeCredits);
                }
            };
            if ($title instanceof Movie) {
                $writeTitle();
            } elseif (!$this->placements->apply($message->operationId, $title, $provider, $match->metadata, $match->aired, meanwhile: $writeTitle)) {
                $this->review->recordMissingOrdering($titleId, $this->clock->now());

                return null;
            }

            return $title;
        });
        if ($title instanceof TvSeries && $prepared !== null && $this->credits->write($title, $prepared->episodeCredits, $prepared->episodeCreditsDueAt)) {
            $prepared->creditsChanged = true;
        }

        return $title !== null;
    }
}
