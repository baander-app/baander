<?php

declare(strict_types=1);

namespace App\Tests\Unit\UserPreference\Application\Service;

use App\Catalog\Application\Dto\WatchableVideo;
use App\Catalog\Application\Port\AudioTrackInventoryPort;
use App\Catalog\Application\Port\WatchableTitlePortInterface;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\UserPreference\Application\Service\AudioTrackPreferences;
use App\UserPreference\Domain\Model\AudioChoice;
use App\UserPreference\Domain\Model\SeriesAudioPreference;
use App\UserPreference\Domain\Repository\SeriesAudioPreferenceRepositoryInterface;
use App\UserPreference\Domain\Service\AudioResolver;
use PHPUnit\Framework\TestCase;

final class AudioTrackPreferencesTest extends TestCase
{
    public function testSaveDerivesIntentFromAuthorizedInventoryAndSeries(): void
    {
        $member = Uuid::generate();
        $series = Uuid::generate();
        $episode = new PublicId();
        $video = new PublicId();
        $titles = $this->createMock(WatchableTitlePortInterface::class);
        $titles->expects(self::once())->method('forProgress')->with($member, $video, 'episode', $episode)
            ->willReturn(new WatchableVideo(Uuid::generate(), 10, [], seriesId: $series));
        $repository = $this->createMock(SeriesAudioPreferenceRepositoryInterface::class);
        $repository->expects(self::once())->method('save')->with($member, $series, self::callback(
            static fn (AudioChoice $choice): bool => $choice->language === 'da' && $choice->channels === 6 && $choice->commentary === false,
        ), 0)->willReturn(new SeriesAudioPreference(1, AudioChoice::track('da', 6, false)));
        $result = $this->service($titles, $repository)->save($member, $episode, $video, 'a2', 0);
        self::assertSame(1, $result->version);
        self::assertSame('a2', $result->effectiveTrackKey);
        self::assertSame('series', $result->source);
        self::assertSame(['language' => 'da', 'channels' => 6, 'commentary' => false], $result->choice);
    }

    public function testExplicitSelectionKeepsItsKeyWhenSemanticDescriptorsTie(): void
    {
        $titles = $this->createStub(WatchableTitlePortInterface::class);
        $titles->method('forProgress')->willReturn(new WatchableVideo(Uuid::generate(), 10, [], seriesId: Uuid::generate()));
        $repository = $this->createStub(SeriesAudioPreferenceRepositoryInterface::class);
        $repository->method('save')->willReturn(new SeriesAudioPreference(1, AudioChoice::track('da', 6, false)));
        $result = $this->service($titles, $repository)->save(Uuid::generate(), new PublicId(), new PublicId(), 'a3', 0);
        self::assertSame('a3', $result->effectiveTrackKey);
    }

    public function testUnrelatedEpisodeNeverReachesInventoryOrWrites(): void
    {
        $titles = $this->createStub(WatchableTitlePortInterface::class);
        $titles->method('forProgress')->willReturn(null);
        $repository = $this->createMock(SeriesAudioPreferenceRepositoryInterface::class);
        $repository->expects(self::never())->method('save');
        $this->expectException(NotFoundException::class);
        $this->service($titles, $repository)->save(Uuid::generate(), new PublicId(), new PublicId(), 'a1', 0);
    }

    public function testUnknownTrackCannotWriteSemanticChoice(): void
    {
        $titles = $this->createStub(WatchableTitlePortInterface::class);
        $titles->method('forProgress')->willReturn(new WatchableVideo(Uuid::generate(), 10, [], seriesId: Uuid::generate()));
        $repository = $this->createMock(SeriesAudioPreferenceRepositoryInterface::class);
        $repository->expects(self::never())->method('save');
        $this->expectException(InvalidInputException::class);
        $this->service($titles, $repository)->save(Uuid::generate(), new PublicId(), new PublicId(), 'stale-key', 0);
    }

    public function testMovieDefaultsDoNotReadAnySeriesChoice(): void
    {
        $titles = $this->createMock(WatchableTitlePortInterface::class);
        $titles->expects(self::never())->method('forProgress');
        $repository = $this->createMock(SeriesAudioPreferenceRepositoryInterface::class);
        $repository->expects(self::never())->method('find');
        $result = $this->service($titles, $repository)->read(Uuid::generate(), null, new PublicId());
        self::assertNull($result->choice);
        self::assertSame('a1', $result->effectiveTrackKey);
        self::assertSame('source', $result->source);
    }

    public function testMissingLanguageKeepsSavedChoiceAndResolvesSourceDefault(): void
    {
        $series = Uuid::generate();
        $member = Uuid::generate();
        $titles = $this->createStub(WatchableTitlePortInterface::class);
        $titles->method('forProgress')->willReturn(new WatchableVideo(Uuid::generate(), 10, [], seriesId: $series));
        $saved = AudioChoice::track('fr', 6, false);
        $repository = $this->createStub(SeriesAudioPreferenceRepositoryInterface::class);
        $repository->method('find')->willReturn(new SeriesAudioPreference(2, $saved));
        $result = $this->service($titles, $repository)->read($member, new PublicId(), new PublicId());
        self::assertSame(['language' => 'fr', 'channels' => 6, 'commentary' => false], $result->choice);
        self::assertSame('a1', $result->effectiveTrackKey);
        self::assertSame('source', $result->source);
    }

    private function service(WatchableTitlePortInterface $titles, SeriesAudioPreferenceRepositoryInterface $repository): AudioTrackPreferences
    {
        $transactions = $this->createStub(TransactionPortInterface::class);
        $transactions->method('run')->willReturnCallback(static fn (callable $operation): mixed => $operation());
        $scopes = $this->createStub(LibraryReadScopeProviderInterface::class);
        $scopes->method('forUser')->willReturn(LibraryReadScope::unrestricted());
        $inventory = $this->createStub(AudioTrackInventoryPort::class);
        $inventory->method('tracks')->willReturn([
            ['key' => 'a1', 'index' => 1, 'language' => 'eng', 'title' => 'English', 'codec' => 'aac', 'channels' => 2, 'isDefault' => true, 'isCommentary' => false],
            ['key' => 'a2', 'index' => 2, 'language' => 'dan', 'title' => 'Danish 5.1', 'codec' => 'ac3', 'channels' => 6, 'isDefault' => false, 'isCommentary' => false],
            ['key' => 'a3', 'index' => 3, 'language' => 'dan', 'title' => 'Danish 5.1', 'codec' => 'ac3', 'channels' => 6, 'isDefault' => false, 'isCommentary' => false],
            ['key' => 'a4', 'index' => 4, 'language' => 'dan', 'title' => 'Director Commentary', 'codec' => 'ac3', 'channels' => 6, 'isDefault' => false, 'isCommentary' => true],
        ]);
        return new AudioTrackPreferences($transactions, $titles, $inventory, $scopes, $repository, new AudioResolver());
    }
}
