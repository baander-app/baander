<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Application\Intro;

use App\Catalog\Application\Command\Intro\RequestSeasonIntroCommand;
use App\Catalog\Application\Command\Intro\SetEpisodeIntroCommand;
use App\Catalog\Application\Command\Intro\UpdateIntroSettingsCommand;
use App\Catalog\Application\Model\IntroDecision;
use App\Catalog\Application\Model\IntroPlacement;
use App\Catalog\Application\Port\IntroAnalysisRequestPort;
use App\Catalog\Application\Port\IntroAnalysisRunStoreInterface;
use App\Catalog\Application\Port\IntroDecisionStoreInterface;
use App\Catalog\Application\Service\Intro\IntroAdministration;
use App\Catalog\Application\Service\IntroAnalysisInlineRunner;
use App\Library\Application\Port\LibraryIntroSettingsInterface;
use App\Library\Domain\Model\Library;
use App\Library\Domain\ValueObject\LibrarySlug;
use App\Library\Domain\ValueObject\LibraryPath;
use App\Library\Domain\ValueObject\LibraryType;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Port\JobMonitorAdministrationInterface;
use App\Shared\Application\Port\SleeperInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\FilesystemType;
use PHPUnit\Framework\TestCase;

final class IntroAdministrationTest extends TestCase
{
    public function testUpdatingTheSwitchUsesTheLibrarySettingsPort(): void
    {
        $library = $this->library();
        $settings = $this->createMock(LibraryIntroSettingsInterface::class);
        $settings->expects(self::once())->method('update')->with('television', true)->willReturn([
            'libraryId' => $library->getId(),
            'enabled' => true,
        ]);

        self::assertTrue($this->service($library, libraries: $settings)->update(new UpdateIntroSettingsCommand('television', true))['enabled']);
    }

    public function testDisabledLibraryRejectsReruns(): void
    {
        $requests = $this->createMock(IntroAnalysisRequestPort::class);
        $requests->expects(self::never())->method('requestSeason');
        $this->expectException(ConflictException::class);
        $this->service($this->library(), requests: $requests)->request(new RequestSeasonIntroCommand('television', self::season()));
    }

    public function testCorrectionUsesTheSelectedFileHashAndReturnsPersistedValue(): void
    {
        $library = $this->library();
        $placement = $this->placement($library);
        $store = $this->createMock(IntroDecisionStoreInterface::class);
        $saved = null;
        $store->method('seasonPlacements')->willReturn([$placement]);
        $store->method('seasons')->willReturn($this->seasons());
        $store->method('resolveSeason')->willReturn(Uuid::v7());
        $store->expects(self::once())->method('saveManual')->willReturnCallback(static function (IntroDecision $decision) use (&$saved, $placement): bool {
            self::assertSame($placement->fileHash, $decision->fileHash);
            self::assertSame(490000, $decision->startMs);
            self::assertSame(580000, $decision->endMs);
            $saved = $decision;
            return true;
        });
        $store->method('find')->willReturnCallback(static function () use (&$saved): ?IntroDecision {
            return $saved;
        });
        $result = $this->service($library, $store)->correct(new SetEpisodeIntroCommand('television', self::season(), (string) $placement->episodePublicId, (string) $placement->placementPublicId, false, 490, 580));
        self::assertSame('manual', $result['source']);
        self::assertEquals(580, $result['endSeconds']);
    }

    public function testVetoRemainsAvailableWithAnalysisDisabled(): void
    {
        $library = $this->library();
        $placement = $this->placement($library);
        $store = $this->createMock(IntroDecisionStoreInterface::class);
        $store->method('seasons')->willReturn($this->seasons());
        $store->method('resolveSeason')->willReturn(Uuid::v7());
        $store->method('seasonPlacements')->willReturn([$placement]);
        $store->expects(self::once())->method('saveManual')->willReturnCallback(static function (IntroDecision $decision): bool {
            self::assertSame('no_intro', $decision->outcome);
            self::assertNull($decision->startMs);
            return true;
        });
        $this->service($library, $store)->correct(new SetEpisodeIntroCommand('television', self::season(), (string) $placement->episodePublicId, (string) $placement->placementPublicId, true));
    }

    public function testForeignEditionIsRejected(): void
    {
        $this->expectException(NotFoundException::class);
        $this->service($this->library())->correct(new SetEpisodeIntroCommand('television', self::season(), (string) new PublicId(), (string) new PublicId(), true));
    }

    public function testVetoCannotCarryOffsets(): void
    {
        $library = $this->library();
        $store = $this->createStub(IntroDecisionStoreInterface::class);
        $placement = $this->placement($library);
        $store->method('seasons')->willReturn($this->seasons());
        $store->method('resolveSeason')->willReturn(Uuid::v7());
        $store->method('seasonPlacements')->willReturn([$placement]);
        $this->expectException(InvalidInputException::class);
        $this->service($library, $store)->correct(new SetEpisodeIntroCommand('television', self::season(), (string) $placement->episodePublicId, (string) $placement->placementPublicId, true, 5, 10));
    }

    public function testReversedBoundariesAreRejectedBeforeSaving(): void
    {
        $library = $this->library();
        $placement = $this->placement($library);
        $store = $this->createMock(IntroDecisionStoreInterface::class);
        $store->method('seasons')->willReturn($this->seasons());
        $store->method('resolveSeason')->willReturn(Uuid::v7());
        $store->method('seasonPlacements')->willReturn([$placement]);
        $store->expects(self::never())->method('saveManual');
        $this->expectException(InvalidInputException::class);
        $this->service($library, $store)->correct(new SetEpisodeIntroCommand('television', self::season(), (string) $placement->episodePublicId, (string) $placement->placementPublicId, false, 580, 490));
    }

    public function testNonFiniteBoundaryIsRejectedBeforeSaving(): void
    {
        $library = $this->library();
        $placement = $this->placement($library);
        $store = $this->createMock(IntroDecisionStoreInterface::class);
        $store->method('seasons')->willReturn($this->seasons());
        $store->method('resolveSeason')->willReturn(Uuid::v7());
        $store->method('seasonPlacements')->willReturn([$placement]);
        $store->expects(self::never())->method('saveManual');
        $this->expectException(InvalidInputException::class);
        $this->service($library, $store)->correct(new SetEpisodeIntroCommand('television', self::season(), (string) $placement->episodePublicId, (string) $placement->placementPublicId, false, NAN, 580));
    }

    public function testChangedFileDuringSaveIsAConflict(): void
    {
        $library = $this->library();
        $placement = $this->placement($library);
        $store = $this->createMock(IntroDecisionStoreInterface::class);
        $store->method('seasons')->willReturn($this->seasons());
        $store->method('resolveSeason')->willReturn(Uuid::v7());
        $store->method('seasonPlacements')->willReturn([$placement]);
        $store->expects(self::once())->method('saveManual')->willReturn(false);
        $this->expectException(ConflictException::class);
        $this->service($library, $store)->correct(new SetEpisodeIntroCommand('television', self::season(), (string) $placement->episodePublicId, (string) $placement->placementPublicId, false, 490, 580));
    }

    public function testEpisodeAndPlacementMustIdentifyTheSameLink(): void
    {
        $library = $this->library();
        $first = $this->placement($library);
        $second = $this->placement($library);
        $store = $this->createMock(IntroDecisionStoreInterface::class);
        $store->method('resolveSeason')->willReturn(Uuid::v7());
        $store->method('seasonPlacements')->willReturn([$first, $second]);
        $store->expects(self::never())->method('saveManual');
        $this->expectException(NotFoundException::class);

        $this->service($library, $store)->correct(new SetEpisodeIntroCommand(
            'television',
            self::season(),
            (string) $first->episodePublicId,
            (string) $second->placementPublicId,
            true,
        ));
    }

    private function service(
        Library $library,
        ?IntroDecisionStoreInterface $store = null,
        ?IntroAnalysisRequestPort $requests = null,
        ?LibraryIntroSettingsInterface $libraries = null,
    ): IntroAdministration {
        if ($libraries === null) {
            $libraries = $this->createStub(LibraryIntroSettingsInterface::class);
            $libraries->method('read')->willReturn(['libraryId' => $library->getId(), 'enabled' => $library->isIntroAnalysisEnabled()]);
        }
        if ($store === null) {
            $store = $this->createStub(IntroDecisionStoreInterface::class);
            $store->method('seasons')->willReturn($this->seasons());
            $store->method('resolveSeason')->willReturn(Uuid::v7());
            $store->method('seasonPlacements')->willReturn([]);
        }
        $requests ??= $this->createStub(IntroAnalysisRequestPort::class);
        return new IntroAdministration($libraries, $store, $requests, new IntroAnalysisInlineRunner(
            $requests,
            $this->createStub(JobMonitorAdministrationInterface::class),
            $this->createStub(IntroAnalysisRunStoreInterface::class),
            $this->createStub(SleeperInterface::class),
        ));
    }

    private function library(): Library
    {
        return Library::create('Television', new LibrarySlug('television'), new LibraryPath('/media/tv'), LibraryType::TvShow, FilesystemType::Local);
    }

    private static function season(): string
    {
        return 'abcdefghijklmnopqrstu';
    }

    /** @return list<array{seasonId: string, seasonNumber: int, seriesTitle: string}> */
    private function seasons(): array
    {
        return [['seasonId' => self::season(), 'seasonNumber' => 1, 'seriesTitle' => 'Series']];
    }

    private function placement(Library $library): IntroPlacement
    {
        return new IntroPlacement(Uuid::v7(), $library->getId(), Uuid::v7(), Uuid::v7(), new PublicId(), new PublicId(), 'hash', '/media/tv/episode.mkv', [], 1800000, Uuid::v7(), new PublicId());
    }
}
