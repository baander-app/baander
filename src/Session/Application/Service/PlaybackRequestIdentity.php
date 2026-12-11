<?php

declare(strict_types=1);

namespace App\Session\Application\Service;

use App\Session\Application\Port\PlaybackOperation;

final class PlaybackRequestIdentity
{
    /** @param array<string,mixed> $input */
    public static function digest(PlaybackOperation $operation, array $input): string
    {
        unset($input['expectedRevision'], $input['type']);
        // Re-registering a page changes its incarnation, not its original command intent.
        if (in_array($operation, [PlaybackOperation::Control, PlaybackOperation::Override, PlaybackOperation::Advance], true)) {
            unset($input['incarnationId']);
        }
        ksort($input);
        return hash('xxh128', json_encode(['operation' => $operation->value, 'input' => $input], JSON_THROW_ON_ERROR));
    }
}
