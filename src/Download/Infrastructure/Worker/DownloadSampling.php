<?php

declare(strict_types=1);

namespace App\Download\Infrastructure\Worker;

use App\Download\Application\Service\EstimateKeys;
use App\Download\Domain\Model\DownloadEstimate;
use App\Download\Domain\Model\EstimateRequest;
use App\Download\Domain\Model\EstimateResult;
use App\Download\Domain\Model\OfflineDownload;
use App\Download\Domain\Model\ScoreBasis;
use App\Download\Domain\Repository\DownloadEstimateRepositoryInterface;
use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\DTO\OfflineEstimateRequest;
use App\Transcode\Application\DTO\VmafModel;
use App\Transcode\Application\Exception\OfflineEncodeFailedException;
use App\Transcode\Application\Port\OfflineEncodeInterface;
use App\Transcode\Application\Port\OfflineEncodeMonitorInterface;
use DateTimeImmutable;

/**
 * Measures a quality-level selection by its samples in a media child: for an estimate, or as the
 * first stage of a download that has none. A download takes a result its samples were measured for
 * within DownloadEstimate::FRESH_DAYS under any model, since it needs only the size; otherwise it
 * measures them scored for a desktop screen and keeps the result as its member's estimate.
 */
final readonly class DownloadSampling
{
    public function __construct(
        private OfflineEncodeInterface $encode,
        private DownloadEstimateRepositoryInterface $estimates,
        private EstimateKeys $keys,
    ) {
    }

    /**
     * @param string $directory where the samples and their records stay between runs
     * @param int $threads the threads each sample's encode takes
     * @return ?EstimateResult null when the monitor stopped the measurement
     *
     * @throws OfflineEncodeFailedException
     */
    public function measure(Uuid $video, EstimateRequest $request, string $directory, OfflineEncodeMonitorInterface $monitor, int $threads, ?string $pinnedEncoder = null): ?EstimateResult
    {
        $source = $request->source;
        $selection = $request->selection;
        $measured = $this->encode->estimate(new OfflineEstimateRequest(
            $video,
            $source->contentHash,
            $source->sizeBytes,
            $source->modifiedAt,
            (string) $selection->resolution,
            (string) $selection->videoCodec,
            (int) $selection->rateValue,
            $selection->audioStreams,
            $selection->copiedAudioStreams,
            $selection->keepHdr,
            $pinnedEncoder,
            VmafModel::from($request->model),
            $directory,
            $threads,
        ), $monitor);

        return $measured === null ? null : new EstimateResult(
            $measured->estimatedBytes,
            $measured->samples,
            $measured->model->value,
            $measured->meanScore,
            $measured->lowScore,
            ScoreBasis::from($measured->basis->value),
        );
    }

    /**
     * @return ?EstimateResult null when the monitor stopped the measurement
     *
     * @throws OfflineEncodeFailedException
     */
    public function forDownload(OfflineDownload $download, Uuid $video, string $directory, OfflineEncodeMonitorInterface $monitor, int $threads): ?EstimateResult
    {
        $request = new EstimateRequest($download->getState()->sourcePin, $download->getSelection(), VmafModel::Desktop->value);
        $keys = $this->keys->keys($request);
        $cached = $keys === null ? null : $this->estimates->latestResult($keys['sampleKey'], null, DownloadEstimate::freshSince(new DateTimeImmutable()));
        if ($cached !== null) {
            return $cached;
        }
        $result = $this->measure($video, $request, $directory, $monitor, $threads, $download->getState()->encoderPin?->encoder);
        if ($result !== null && $keys !== null) {
            $this->estimates->record(DownloadEstimate::measured($download->getUserId(), $video, $keys['sampleKey'], $keys['cacheKey'], $request, $result));
        }

        return $result;
    }
}
