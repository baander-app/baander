<?php

declare(strict_types=1);

namespace App\Tests\Unit\Download\Interface;

use App\Download\Application\DTO\DownloadChoiceReason;
use App\Catalog\Application\Dto\VideoTitleKind;
use App\Download\Application\DTO\RequestedRate;
use App\Download\Domain\Model\CancellationReason;
use App\Download\Domain\Model\DownloadState;
use App\Download\Domain\Model\EstimateState;
use App\Download\Domain\Model\FailureReason;
use App\Download\Domain\Model\PauseReason;
use App\Download\Domain\Model\PreparationStage;
use App\Download\Domain\Model\QueueReason;
use App\Download\Domain\Model\RateMode;
use App\Download\Domain\Model\ScoreBasis;
use App\Download\Interface\Resource\DownloadChoicesResource;
use App\Download\Interface\Resource\DownloadEstimateResource;
use App\Download\Interface\Resource\DownloadResource;
use App\Transcode\Application\DTO\OfflineEncodeError;
use App\Transcode\Application\DTO\ScoreBasis as MeasuredScoreBasis;
use App\Transcode\Application\DTO\VmafModel;
use App\Transcode\Infrastructure\FFmpeg\Download\QualityLevels;
use BackedEnum;
use PHPUnit\Framework\TestCase;

final class DownloadEstimateContractTest extends TestCase
{
    public function testTheEstimateResourceListsEveryValueAnEstimateCanHold(): void
    {
        self::assertEqualsCanonicalizing(self::values(EstimateState::cases()), DownloadEstimateResource::STATES);
        self::assertEqualsCanonicalizing(self::values(VmafModel::cases()), DownloadEstimateResource::MODELS);
        self::assertEqualsCanonicalizing(self::values(ScoreBasis::cases()), DownloadEstimateResource::BASES);
        self::assertEqualsCanonicalizing(self::values(MeasuredScoreBasis::cases()), DownloadEstimateResource::BASES);
        self::assertEqualsCanonicalizing([...self::values(FailureReason::cases()), ...self::values(CancellationReason::cases())], DownloadEstimateResource::REASONS);
    }

    public function testTheDownloadResourceListsEveryValueADownloadCanHold(): void
    {
        self::assertEqualsCanonicalizing(self::values(DownloadState::cases()), DownloadResource::STATES);
        self::assertEqualsCanonicalizing(self::values(PreparationStage::cases()), DownloadResource::STAGES);
        self::assertEqualsCanonicalizing(self::values(RateMode::cases()), RequestedRate::MODES);
        self::assertEqualsCanonicalizing(
            [...self::values(QueueReason::cases()), ...self::values(PauseReason::cases()), ...self::values(FailureReason::cases()), ...self::values(CancellationReason::cases())],
            DownloadResource::REASONS,
        );
        self::assertEqualsCanonicalizing(self::values(VideoTitleKind::cases()), DownloadResource::TITLE_KINDS);
    }

    public function testTheChoicesResourceListsEveryReasonAnOptionCanCarry(): void
    {
        $elsewhere = [DownloadChoiceReason::ImageSubtitle->value, DownloadChoiceReason::RateTooLow->value];

        self::assertEqualsCanonicalizing(
            array_values(array_diff(self::values(DownloadChoiceReason::cases()), $elsewhere)),
            DownloadChoicesResource::REASONS,
            'An image subtitle is marked on its track, and a rate is judged with a whole selection.',
        );
    }

    public function testADownloadFailsWithTheReasonAnEncodeEndedWith(): void
    {
        self::assertSame([], array_diff(self::values(OfflineEncodeError::cases()), self::values(FailureReason::cases())));
    }

    public function testARequestNamesTheQualityLevelsTheEncodesHave(): void
    {
        self::assertSame(QualityLevels::HIGHEST, RequestedRate::QUALITY_LEVELS);
    }

    /**
     * @param list<BackedEnum> $cases
     * @return list<int|string>
     */
    private static function values(array $cases): array
    {
        return array_column($cases, 'value');
    }
}
