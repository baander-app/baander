<?php

declare(strict_types=1);

namespace App\Download\Application\Service;

use App\Catalog\Application\Dto\VideoSourceMetadata;
use App\Catalog\Application\Port\VideoPortInterface;
use App\Download\Application\DTO\DownloadChoiceReason;
use App\Download\Application\DTO\DownloadDevice;
use App\Download\Application\DTO\DownloadEstimateAnswer;
use App\Download\Application\DTO\DownloadRefusal;
use App\Download\Application\DTO\RequestedDownloadSelection;
use App\Download\Application\Port\DownloadSourcePinsInterface;
use App\Download\Domain\Model\CancellationReason;
use App\Download\Domain\Model\DownloadEstimate;
use App\Download\Domain\Model\EstimateRequest;
use App\Download\Domain\Model\RateMode;
use App\Download\Domain\Model\SourcePin;
use App\Download\Domain\Repository\DownloadEstimateRepositoryInterface;
use App\Media\Application\Port\MediaReadScopeProviderInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\DTO\VmafModel;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * A download's estimated size for a selection the choices offer. The Original, the bitrate mode and
 * the size mode are computed at once: the source file's size, the rate over the source's duration,
 * the target. A quality level is measured by sample encodes in a download slot and scored with the
 * VMAF model for the device's screen class; a result measured for the same samples and model within
 * DownloadEstimate::FRESH_DAYS answers at once. A member measures one estimate at a time: a request
 * cancels the member's other waiting or running estimates.
 */
final readonly class DownloadEstimator
{
    public function __construct(
        private DownloadChoices $choices,
        private MediaReadScopeProviderInterface $scopes,
        private VideoPortInterface $videos,
        private DownloadSourcePinsInterface $pins,
        private EstimateKeys $keys,
        private DownloadEstimateRepositoryInterface $estimates,
        private TransactionPortInterface $transaction,
    ) {
    }

    /**
     * @param string $screenClass the class of the screen the device plays on, which picks the VMAF model
     *
     * @throws InvalidArgumentException when the selection is incomplete or names a resolution, codec or audio track the video does not offer
     */
    public function estimate(Uuid $member, PublicId $video, DownloadDevice $device, string $screenClass, RequestedDownloadSelection $requested): DownloadEstimateAnswer|DownloadRefusal|DownloadChoiceReason
    {
        $selection = $requested->selection();
        $choices = $this->choices->choices($member, $video, $device);
        if ($choices instanceof DownloadRefusal) {
            return $choices;
        }
        $refusal = $choices->refusalFor($selection);
        if ($refusal !== null) {
            return $refusal === DownloadChoiceReason::DownloadsDisabled ? DownloadRefusal::DownloadsDisabled : $refusal;
        }
        $source = $this->videos->getSourceMetadata($video, $this->scopes->forUser($member)->getLibraries());
        $pin = $source === null ? null : $this->pin($source);
        if ($source === null || $pin === null) {
            return DownloadRefusal::MediaUnavailable;
        }

        return match ($selection->original ? null : $selection->rateMode) {
            null => DownloadEstimateAnswer::computed($pin->sizeBytes),
            RateMode::Bitrate => DownloadEstimateAnswer::computed(self::bitrateBytes((int) $selection->rateValue, $source)),
            RateMode::Size => DownloadEstimateAnswer::computed((int) $selection->rateValue),
            RateMode::Quality => $this->measured($member, $source, new EstimateRequest($pin, $selection, self::model($screenClass)->value)),
        };
    }

    /** The member's measured estimate; null for another member's or none. */
    public function show(Uuid $member, PublicId $estimate): ?DownloadEstimateAnswer
    {
        $found = $this->estimates->findByPublicId($estimate);

        return $found === null || !$found->getUserId()->equals($member)
            ? null
            : DownloadEstimateAnswer::measured($found, $this->estimates->position($found));
    }

    /** The VMAF v1 model trained for the viewing distance and display of the screen class. */
    public static function model(string $screenClass): VmafModel
    {
        return match ($screenClass) {
            'phone', 'tablet' => VmafModel::Handheld,
            'tv_2160p' => VmafModel::Television4k,
            default => VmafModel::Desktop,
        };
    }

    private function measured(Uuid $member, VideoSourceMetadata $source, EstimateRequest $request): DownloadEstimateAnswer|DownloadChoiceReason
    {
        $keys = $this->keys->keys($request);
        if ($keys === null) {
            return DownloadChoiceReason::ServerCannotEncode;
        }
        $estimate = $this->transaction->run(fn (): DownloadEstimate => $this->request($member, $source->videoId, $request, $keys['sampleKey'], $keys['cacheKey']));

        return DownloadEstimateAnswer::measured($estimate, $this->estimates->position($estimate));
    }

    /**
     * Under the member's request lock: the member's other pending estimates are cancelled, and the
     * member's estimate under the cache key is kept while it waits, runs or is fresh, answered by a
     * fresh result measured for another member, or measured again.
     */
    private function request(Uuid $member, Uuid $video, EstimateRequest $request, string $sampleKey, string $cacheKey): DownloadEstimate
    {
        $this->estimates->lockRequests($member);
        $mine = $this->estimates->lockOwnedBy($member);
        $own = array_find($mine, static fn (DownloadEstimate $estimate): bool => $estimate->getCacheKey() === $cacheKey);
        foreach ($mine as $estimate) {
            if ($estimate !== $own && $estimate->cancel(CancellationReason::Member)) {
                $this->estimates->save($estimate);
            }
        }
        $now = new DateTimeImmutable();
        if ($own !== null && ($own->isPending() || $own->isFresh($now))) {
            return $own;
        }
        $cached = $this->estimates->latestResult($sampleKey, $cacheKey, DownloadEstimate::freshSince($now));
        if ($own !== null) {
            if ($cached === null) {
                $own->requeue($now);
            } else {
                $own->answer($cached, $now);
            }
            $this->estimates->save($own);

            return $own;
        }
        $estimate = $cached === null
            ? DownloadEstimate::request($member, $video, $sampleKey, $cacheKey, $request)
            : DownloadEstimate::measured($member, $video, $sampleKey, $cacheKey, $request, $cached);
        $this->estimates->add($estimate);

        return $estimate;
    }

    /** A disc title's backup pins only its hash and catalogued size, which the encode does not compare. */
    private function pin(VideoSourceMetadata $source): ?SourcePin
    {
        return $source->discTitle === null ? $this->pins->pin($source->hash, $source->filePath) : new SourcePin($source->hash, $source->size, 0);
    }

    private static function bitrateBytes(int $bitsPerSecond, VideoSourceMetadata $source): int
    {
        return (int) ceil($bitsPerSecond * max(0.0, $source->duration ?? 0.0) / 8);
    }
}
