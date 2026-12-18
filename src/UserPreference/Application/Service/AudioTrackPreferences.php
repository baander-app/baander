<?php

declare(strict_types=1);

namespace App\UserPreference\Application\Service;

use App\Catalog\Application\Port\AudioTrackInventoryPort;
use App\Catalog\Application\Port\WatchableTitlePortInterface;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\UserPreference\Application\DTO\AudioSelectionView;
use App\UserPreference\Application\Port\AudioTrackPreferencesPortInterface;
use App\UserPreference\Domain\Model\AudioCandidate;
use App\UserPreference\Domain\Model\AudioChoice;
use App\UserPreference\Domain\Model\SeriesAudioPreference;
use App\UserPreference\Domain\Repository\SeriesAudioPreferenceRepositoryInterface;
use App\UserPreference\Domain\Service\AudioResolver;

final readonly class AudioTrackPreferences implements AudioTrackPreferencesPortInterface
{
    public function __construct(
        private TransactionPortInterface $transactions,
        private WatchableTitlePortInterface $titles,
        private AudioTrackInventoryPort $inventory,
        private LibraryReadScopeProviderInterface $scopes,
        private SeriesAudioPreferenceRepositoryInterface $preferences,
        private AudioResolver $resolver,
    ) {
    }

    public function read(Uuid $userId, ?PublicId $episodeId, PublicId $videoId): AudioSelectionView
    {
        return $this->operate($userId, $episodeId, $videoId, 'read', null, 0);
    }

    public function resolve(Uuid $userId, ?Uuid $seriesId, array $tracks): AudioSelectionView
    {
        $preference = $seriesId === null ? new SeriesAudioPreference(0, null) : $this->preferences->find($userId, $seriesId);
        return $this->view($preference, array_map(static fn (array $track): AudioCandidate => new AudioCandidate(
            $track['key'],
            $track['language'],
            $track['channels'],
            $track['isCommentary'],
            $track['isDefault'],
            $track['title'] ?? null,
        ), $tracks));
    }

    public function save(Uuid $userId, PublicId $episodeId, PublicId $videoId, string $trackKey, int $expectedVersion): AudioSelectionView
    {
        return $this->operate($userId, $episodeId, $videoId, 'save', $trackKey, $expectedVersion);
    }

    public function reset(Uuid $userId, PublicId $episodeId, PublicId $videoId, int $expectedVersion): AudioSelectionView
    {
        return $this->operate($userId, $episodeId, $videoId, 'reset', null, $expectedVersion);
    }

    private function operate(Uuid $userId, ?PublicId $episodeId, PublicId $videoId, string $operation, ?string $trackKey, int $expectedVersion): AudioSelectionView
    {
        if ($expectedVersion < 0) {
            throw new InvalidInputException('The expected preference version must be nonnegative.');
        }
        return $this->transactions->run(function () use ($userId, $episodeId, $videoId, $operation, $trackKey, $expectedVersion): AudioSelectionView {
            $title = $episodeId === null ? null : $this->titles->forProgress($userId, $videoId, 'episode', $episodeId);
            if ($episodeId !== null && $title?->seriesId === null) {
                throw new NotFoundException('The episode is not available for this video.');
            }
            $inventory = $this->inventory->tracks($videoId, $this->scopes->forUser($userId));
            if ($inventory === null) {
                throw new NotFoundException('The audio inventory is not available.');
            }
            $tracks = array_map(static fn (array $track): AudioCandidate => new AudioCandidate(
                $track['key'],
                $track['language'],
                $track['channels'],
                $track['isCommentary'],
                $track['isDefault'],
                $track['title'],
            ), $inventory);
            $preference = $title?->seriesId === null ? new SeriesAudioPreference(0, null) : match ($operation) {
                'save' => $this->preferences->save($userId, $title->seriesId, $this->choice($tracks, $trackKey), $expectedVersion),
                'reset' => $this->preferences->reset($userId, $title->seriesId, $expectedVersion),
                default => $this->preferences->find($userId, $title->seriesId),
            };
            $view = $this->view($preference, $tracks);
            // A concrete gesture chooses this episode's key even when semantic descriptors tie.
            return $operation === 'save'
                ? new AudioSelectionView($view->version, $view->choice, $trackKey, 'series')
                : $view;
        });
    }

    /** @param list<AudioCandidate> $tracks */
    private function choice(array $tracks, ?string $trackKey): AudioChoice
    {
        if ($trackKey === null) {
            throw new InvalidInputException('An audio track key is required.');
        }
        foreach ($tracks as $track) {
            if ($track->key === $trackKey) {
                return $track->choice();
            }
        }
        throw new InvalidInputException('The selected audio track is no longer available.');
    }

    /** @param list<AudioCandidate> $tracks */
    private function view(SeriesAudioPreference $preference, array $tracks): AudioSelectionView
    {
        $resolved = $this->resolver->resolve($preference->choice, $tracks);
        $choice = $resolved->remembered;
        return new AudioSelectionView($preference->version, $choice === null ? null : [
            'language' => $choice->language, 'channels' => $choice->channels, 'commentary' => $choice->commentary,
        ], $resolved->trackKey, $resolved->source);
    }
}
