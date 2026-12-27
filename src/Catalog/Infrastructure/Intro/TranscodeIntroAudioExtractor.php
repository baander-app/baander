<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Intro;

use App\Catalog\Application\Intro\AudioFingerprint;
use App\Catalog\Application\Intro\IntroAudioExtractionException;
use App\Transcode\Application\Port\Intro\AudioFingerprintExtractionException;
use App\Catalog\Application\Intro\IntroAudioExtractorInterface;
use App\Transcode\Application\Port\Intro\RawAudioFingerprintPort;

final readonly class TranscodeIntroAudioExtractor implements IntroAudioExtractorInterface
{
    public function __construct(private RawAudioFingerprintPort $fingerprints)
    {
    }

    public function extract(
        string $path,
        int $streamIndex,
        int $startMs,
        int $durationMs,
        float $sourceTimestampOrigin = 0.0,
        ?callable $continue = null,
    ): AudioFingerprint {
        // The analysis names the file as the scan found it, which can be a link inside its library. Nothing
        // of the file reaches a member, only positions in it.
        clearstatcache(true, $path);
        $path = realpath($path) ?: $path;
        try {
            $result = $this->fingerprints->extract($path, $streamIndex, $startMs, $durationMs, $sourceTimestampOrigin, $continue);
        } catch (AudioFingerprintExtractionException $error) {
            throw new IntroAudioExtractionException($error->getMessage(), previous: $error, sourceFailure: $error->sourceFailure);
        }

        return new AudioFingerprint($result->words, $result->stepMs, $result->contextMs, $result->version);
    }
}
