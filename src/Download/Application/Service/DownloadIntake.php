<?php

declare(strict_types=1);

namespace App\Download\Application\Service;

use App\Download\Application\DTO\DownloadDevice;
use App\Download\Application\DTO\DownloadSource;
use App\Download\Application\DTO\OfferedDownload;
use App\Download\Application\Settings\DownloadSettingDefinitions;
use App\Download\Domain\Model\DownloadEstimate;
use App\Download\Domain\Model\DownloadSelection;
use App\Download\Domain\Model\EstimateRequest;
use App\Download\Domain\Model\EstimateResult;
use App\Download\Domain\Model\OfflineDownload;
use App\Download\Domain\Model\RateMode;
use App\Download\Domain\Repository\DownloadEstimateRepositoryInterface;
use App\Download\Domain\Repository\OfflineDownloadRepositoryInterface;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\DTO\VmafModel;
use App\UserPreference\Application\Port\UserSettingsContractInterface;
use DateTimeImmutable;

/**
 * Puts a member's new download in the queue, inside the caller's transaction and under the
 * member's request lock. A conversion reserves 2.2 times the size it is computed to have, or that
 * a fresh estimate of its samples measured, which it keeps; a quality level without one reserves
 * once its samples ran. The storage then admits it or makes it wait. An Original's checksum is
 * queued for once the caller's command returned.
 */
final readonly class DownloadIntake
{
    /** The `reason` of the conflict a member at their limit of downloads at once is answered with. */
    public const string ACTIVE_LIMIT = 'active_limit';

    public function __construct(
        private OfflineDownloadRepositoryInterface $downloads,
        private StorageAdmission $admission,
        private EstimateKeys $keys,
        private DownloadEstimateRepositoryInterface $estimates,
        private UserSettingsContractInterface $settings,
        private OriginalChecksums $checksums,
    ) {
    }

    /** @throws ConflictException when the member has as many downloads queued, preparing or paused as their limit allows */
    public function assertBelowActiveLimit(Uuid $member): void
    {
        $limit = (int) $this->settings->setting($member->toString(), DownloadSettingDefinitions::MAX_ACTIVE)->value;
        if ($limit > 0 && $this->downloads->countActive($member) >= $limit) {
            throw new ConflictException(sprintf('The member has %d downloads queued, preparing or paused, as many as their limit allows.', $limit), ['reason' => self::ACTIVE_LIMIT]);
        }
    }

    /**
     * @param ?int $stored what StorageAdmission::readmit() answered before the transaction
     *
     * @throws ConflictException when the member is at their limit of downloads at once
     */
    public function enqueue(Uuid $member, PublicId $device, DownloadDevice $capabilities, OfferedDownload $offered, string $requestId, ?int $stored): OfflineDownload
    {
        $this->assertBelowActiveLimit($member);
        $source = $offered->source;
        $selection = $offered->selection;
        $estimate = $selection->rateMode === RateMode::Quality && !$selection->original ? $this->measuredBefore($source, $selection) : null;
        $download = OfflineDownload::request($member, $device, $source->metadata->videoId, $selection, $source->pin, $requestId, $estimate, $capabilities->toArray());
        if (!$selection->original) {
            $bytes = $estimate->estimatedBytes ?? $source->computedBytes($selection);
            if ($bytes !== null && $bytes > 0) {
                $download->reserve($bytes);
            }
            $this->admission->admit($download, $stored);
        }
        $this->downloads->add($download);
        $this->checksums->start($download);

        return $download;
    }

    /** A result its samples were measured for within DownloadEstimate::FRESH_DAYS, under any model, since only the size counts. */
    private function measuredBefore(DownloadSource $source, DownloadSelection $selection): ?EstimateResult
    {
        $keys = $this->keys->keys(new EstimateRequest($source->pin, $selection, VmafModel::Desktop->value));

        return $keys === null ? null : $this->estimates->latestResult($keys['sampleKey'], null, DownloadEstimate::freshSince(new DateTimeImmutable()));
    }
}
