<?php

declare(strict_types=1);

namespace App\Tests\Unit\UserPreference\Application\Service;

use App\Catalog\Application\Dto\WatchableVideo;
use App\Catalog\Application\Port\VideoSubtitleInventoryPort;
use App\Catalog\Application\Port\WatchableTitlePortInterface;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Application\Service\SettingDefinitionRegistry;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\UserPreference\Application\Port\UserSettingStoreInterface;
use App\UserPreference\Application\Service\SubtitlePreferences;
use App\UserPreference\Application\Service\UserSettingsReader;
use App\UserPreference\Application\Settings\VideoSettingDefinitions;
use App\UserPreference\Domain\Model\SeriesSubtitlePreference;
use App\UserPreference\Domain\Model\SubtitleChoice;
use App\UserPreference\Domain\Repository\SeriesSubtitlePreferenceRepositoryInterface;
use App\UserPreference\Domain\Service\SubtitleResolver;
use PHPUnit\Framework\TestCase;

final class SubtitlePreferencesTest extends TestCase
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
        $repository = $this->createMock(SeriesSubtitlePreferenceRepositoryInterface::class);
        $repository->expects(self::once())->method('save')->with($member, $series, self::callback(
            static fn (SubtitleChoice $choice): bool => $choice->language === 'en' && $choice->sdh === true && $choice->title === 'English SDH',
        ), 0)->willReturn(new SeriesSubtitlePreference(1, SubtitleChoice::track('eng', false, true, 'English SDH')));
        $result = $this->service($titles, $repository)->save($member, $episode, $video, 's9', 0);
        self::assertSame(1, $result->version);
        self::assertSame('s9', $result->effectiveTrackKey);
        self::assertSame('series', $result->source);
    }

    public function testExplicitSelectionKeepsItsKeyWhenSemanticDescriptorsTie(): void
    {
        $titles = $this->createStub(WatchableTitlePortInterface::class);
        $titles->method('forProgress')->willReturn(new WatchableVideo(Uuid::generate(), 10, [], seriesId: Uuid::generate()));
        $repository = $this->createStub(SeriesSubtitlePreferenceRepositoryInterface::class);
        $repository->method('save')->willReturn(new SeriesSubtitlePreference(1, SubtitleChoice::track('en', false, true, 'English SDH')));
        $result = $this->service($titles, $repository)->save(Uuid::generate(), new PublicId(), new PublicId(), 's10', 0);
        self::assertSame('s10', $result->effectiveTrackKey);
    }

    public function testUnrelatedEpisodeNeverReachesInventoryOrWrites(): void
    {
        $titles = $this->createStub(WatchableTitlePortInterface::class);
        $titles->method('forProgress')->willReturn(null);
        $repository = $this->createMock(SeriesSubtitlePreferenceRepositoryInterface::class);
        $repository->expects(self::never())->method('save');
        $this->expectException(NotFoundException::class);
        $this->service($titles, $repository)->save(Uuid::generate(), new PublicId(), new PublicId(), 's9', 0);
    }

    public function testUnknownTrackCannotWriteSemanticChoice(): void
    {
        $titles = $this->createStub(WatchableTitlePortInterface::class);
        $titles->method('forProgress')->willReturn(new WatchableVideo(Uuid::generate(), 10, [], seriesId: Uuid::generate()));
        $repository = $this->createMock(SeriesSubtitlePreferenceRepositoryInterface::class);
        $repository->expects(self::never())->method('save');
        $this->expectException(InvalidInputException::class);
        $this->service($titles, $repository)->save(Uuid::generate(), new PublicId(), new PublicId(), 'stale-key', 0);
    }

    public function testMovieDefaultsDoNotReadAnySeriesChoice(): void
    {
        $titles = $this->createMock(WatchableTitlePortInterface::class);
        $titles->expects(self::never())->method('forProgress');
        $repository = $this->createMock(SeriesSubtitlePreferenceRepositoryInterface::class);
        $repository->expects(self::never())->method('find');
        $result = $this->service($titles, $repository)->read(Uuid::generate(), null, new PublicId());
        self::assertNull($result->choice);
        self::assertSame('s9', $result->effectiveTrackKey);
    }

    private function service(WatchableTitlePortInterface $titles, SeriesSubtitlePreferenceRepositoryInterface $repository): SubtitlePreferences
    {
        $transactions = $this->createStub(TransactionPortInterface::class);
        $transactions->method('run')->willReturnCallback(static fn (callable $operation): mixed => $operation());
        $scopes = $this->createStub(LibraryReadScopeProviderInterface::class);
        $scopes->method('forUser')->willReturn(LibraryReadScope::unrestricted());
        $inventory = $this->createStub(VideoSubtitleInventoryPort::class);
        $inventory->method('tracks')->willReturn([[
            'key' => 's9', 'index' => 9, 'language' => 'eng', 'title' => 'English SDH', 'codec' => 'subrip',
            'isForced' => false, 'isSdh' => true, 'isDefault' => true, 'isText' => true, 'sourceKind' => 'embedded', 'fontKeys' => [],
        ], [
            'key' => 's10', 'index' => 10, 'language' => 'eng', 'title' => 'English SDH', 'codec' => 'subrip',
            'isForced' => false, 'isSdh' => true, 'isDefault' => false, 'isText' => true, 'sourceKind' => 'embedded', 'fontKeys' => [],
        ]]);
        $store = $this->createStub(UserSettingStoreInterface::class);
        $store->method('find')->willReturn(null);
        $settings = new UserSettingsReader(new SettingDefinitionRegistry([new VideoSettingDefinitions()]), $store, $this->createStub(SystemSettingsPortInterface::class));
        return new SubtitlePreferences($transactions, $titles, $inventory, $scopes, $repository, $settings, new SubtitleResolver());
    }
}
