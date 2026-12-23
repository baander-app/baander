<?php

declare(strict_types=1);

namespace App\Download\Application\Service;

use App\Download\Domain\Model\EstimateRequest;
use App\Transcode\Application\Port\OfflineEncodeInterface;

/**
 * The keys an estimate is cached under. The sample key names what the samples measure: the source's
 * content, the selection's video and audio, the encoder with its FFmpeg build, its quality control and
 * the tone-mapping path; the cache key adds the VMAF model that scores them.
 */
final readonly class EstimateKeys
{
    public function __construct(
        private OfflineEncodeInterface $encode,
    ) {
    }

    /** @return ?array{sampleKey: string, cacheKey: string} null when no media worker qualified an encoder for the selection */
    public function keys(EstimateRequest $request): ?array
    {
        $selection = $request->selection;
        $identity = $this->encode->sampleIdentity((string) $selection->videoCodec, $selection->keepHdr, (int) $selection->rateValue);
        if ($identity === null) {
            return null;
        }
        $sample = hash('sha256', json_encode([
            $request->source->contentHash,
            $selection->resolution,
            $selection->videoCodec,
            $selection->rateValue,
            $selection->keepHdr,
            $selection->audioStreams,
            $selection->copiedAudioStreams,
            $identity,
        ], JSON_THROW_ON_ERROR));

        return ['sampleKey' => $sample, 'cacheKey' => $sample . ':' . $request->model];
    }
}
