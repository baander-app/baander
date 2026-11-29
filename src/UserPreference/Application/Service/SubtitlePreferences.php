<?php

declare(strict_types=1);

namespace App\UserPreference\Application\Service;

use App\Catalog\Application\Port\VideoSubtitleInventoryPort;
use App\Catalog\Application\Port\WatchableTitlePortInterface;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\UserPreference\Application\DTO\SubtitleSelectionView;
use App\UserPreference\Application\Port\SubtitlePreferencesPortInterface;
use App\UserPreference\Application\Settings\VideoSettingDefinitions;
use App\UserPreference\Domain\Model\SubtitleCandidate;
use App\UserPreference\Domain\Model\SubtitleChoice;
use App\UserPreference\Domain\Model\SeriesSubtitlePreference;
use App\UserPreference\Domain\Repository\SeriesSubtitlePreferenceRepositoryInterface;
use App\UserPreference\Domain\Service\SubtitleResolver;

final readonly class SubtitlePreferences implements SubtitlePreferencesPortInterface
{
    public function __construct(
        private TransactionPortInterface $transactions,
        private WatchableTitlePortInterface $titles,
        private VideoSubtitleInventoryPort $inventory,
        private LibraryReadScopeProviderInterface $scopes,
        private SeriesSubtitlePreferenceRepositoryInterface $preferences,
        private UserSettingsReader $settings,
        private SubtitleResolver $resolver,
    ) {
    }

    public function read(Uuid $userId, ?PublicId $episodeId, PublicId $videoId): SubtitleSelectionView
    {
        return $this->operate($userId, $episodeId, $videoId, 'read', null, 0);
    }

    public function resolve(Uuid $userId, ?Uuid $seriesId, array $tracks): SubtitleSelectionView
    {
        $preference = $seriesId === null ? new SeriesSubtitlePreference(0, null) : $this->preferences->find($userId, $seriesId);
        return $this->view($userId, $preference, array_map(static fn (array $track): SubtitleCandidate => new SubtitleCandidate(
            $track['key'],
            $track['language'],
            $track['isForced'],
            $track['isSdh'],
            $track['isDefault'],
            $track['title'],
        ), $tracks));
    }

    public function save(Uuid $userId, PublicId $episodeId, PublicId $videoId, ?string $trackKey, int $expectedVersion): SubtitleSelectionView
    {
        return $this->operate($userId, $episodeId, $videoId, 'save', $trackKey, $expectedVersion);
    }

    public function reset(Uuid $userId, PublicId $episodeId, PublicId $videoId, int $expectedVersion): SubtitleSelectionView
    {
        return $this->operate($userId, $episodeId, $videoId, 'reset', null, $expectedVersion);
    }

    private function operate(Uuid $userId, ?PublicId $episodeId, PublicId $videoId, string $operation, ?string $trackKey, int $expectedVersion): SubtitleSelectionView
    {
        if ($expectedVersion < 0) {
            throw new InvalidInputException('The expected preference version must be nonnegative.');
        }
        return $this->transactions->run(function () use ($userId, $episodeId, $videoId, $operation, $trackKey, $expectedVersion): SubtitleSelectionView {
            $title = $episodeId === null ? null : $this->titles->forProgress($userId, $videoId, 'episode', $episodeId);
            if ($episodeId !== null && $title?->seriesId === null) {
                throw new NotFoundException('The episode is not available for this video.');
            }
            $inventory = $this->inventory->tracks($videoId, $this->scopes->forUser($userId));
            if ($inventory === null) {
                throw new NotFoundException('The subtitle inventory is not available.');
            }
            $tracks = array_map(static fn (array $track): SubtitleCandidate => new SubtitleCandidate(
                $track['key'],
                $track['language'],
                $track['isForced'],
                $track['isSdh'],
                $track['isDefault'],
                $track['title'],
            ), $inventory);
            $preference = $title?->seriesId === null ? new SeriesSubtitlePreference(0, null) : match ($operation) {
                'save' => $this->preferences->save($userId, $title->seriesId, $this->choice($tracks, $trackKey), $expectedVersion),
                'reset' => $this->preferences->reset($userId, $title->seriesId, $expectedVersion),
                default => $this->preferences->find($userId, $title->seriesId),
            };
            $view = $this->view($userId, $preference, $tracks);
            // A concrete gesture chooses this episode's key even when semantic descriptors tie.
            return $operation === 'save'
                ? new SubtitleSelectionView($view->version, $view->choice, $trackKey, 'series')
                : $view;
        });
    }

    /** @param list<SubtitleCandidate> $tracks */
    private function choice(array $tracks, ?string $trackKey): SubtitleChoice
    {
        if ($trackKey === null) {
            return SubtitleChoice::off();
        }
        foreach ($tracks as $track) {
            if ($track->key === $trackKey) {
                return $track->choice();
            }
        }
        throw new InvalidInputException('The selected subtitle track is no longer available.');
    }

    /** @param list<SubtitleCandidate> $tracks */
    private function view(Uuid $userId, SeriesSubtitlePreference $preference, array $tracks): SubtitleSelectionView
    {
        $language = $this->settings->entry($userId, VideoSettingDefinitions::SUBTITLE_LANGUAGE)->value;
        $forcedOnly = $this->settings->entry($userId, VideoSettingDefinitions::SUBTITLE_FORCED_ONLY)->value === true;
        $resolved = $this->resolver->resolve($preference->choice, is_string($language) ? $language : 'source', $forcedOnly, $tracks);
        $choice = $resolved->remembered;
        return new SubtitleSelectionView($preference->version, $choice === null ? null : [
            'mode' => $choice->mode, 'language' => $choice->language, 'forced' => $choice->forced, 'sdh' => $choice->sdh, 'title' => $choice->title,
        ], $resolved->trackKey, $resolved->source);
    }
}
