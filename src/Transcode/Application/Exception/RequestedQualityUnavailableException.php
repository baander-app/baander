<?php

declare(strict_types=1);

namespace App\Transcode\Application\Exception;

use App\Shared\Application\Exception\InvalidInputException;

/**
 * A start named a tier the source does not fit or the quality policy does not qualify, or the source
 * quality where it cannot be encoded. HTTP answers 422 with the reason and the quality in the error
 * details, the reason delivery reports for the same refusal.
 */
final class RequestedQualityUnavailableException extends InvalidInputException
{
    public const string REASON = 'requested_quality_unavailable';

    public static function for(string $qualityTier): self
    {
        return new self(
            sprintf('The %s quality is not available for this video.', $qualityTier),
            ['reason' => self::REASON, 'qualityTier' => $qualityTier],
        );
    }
}
