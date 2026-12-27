<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Outro;

use App\Catalog\Application\Outro\OutroFrame;
use App\Catalog\Application\Outro\OutroVisualExtractionException;
use App\Transcode\Application\Port\Outro\CreditFrameExtractionException;
use App\Catalog\Application\Outro\OutroVisualEvidenceInterface;
use App\Transcode\Application\Port\Outro\RawCreditFrame;
use App\Transcode\Application\Port\Outro\RawCreditFramesPort;

final readonly class TranscodeOutroVisualEvidence implements OutroVisualEvidenceInterface
{
    public function __construct(private RawCreditFramesPort $frames)
    {
    }

    public function frames(string $path, int $startMs, int $durationMs, float $sourceTimestampOrigin = 0.0, ?callable $continue = null): array
    {
        // The analysis names the file as the scan found it, which can be a link inside its library. Nothing
        // of the file reaches a member, only positions in it.
        clearstatcache(true, $path);
        $path = realpath($path) ?: $path;
        try {
            $frames = $this->frames->extract($path, $startMs, $durationMs, $sourceTimestampOrigin, $continue);
        } catch (CreditFrameExtractionException $error) {
            throw new OutroVisualExtractionException($error->getMessage(), previous: $error, sourceFailure: $error->sourceFailure);
        }

        return array_map(
            static fn (RawCreditFrame $frame): OutroFrame => new OutroFrame($frame->positionMs, $frame->pixels, $frame->width, $frame->height),
            $frames,
        );
    }
}
